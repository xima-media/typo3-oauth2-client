<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Service;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Session\Backend\Exception\SessionNotCreatedException;
use Waldhacker\Oauth2Client\Authorization\AuthorizationCallback;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Authorization\PendingAuthorization;
use Waldhacker\Oauth2Client\Exception\DiscoveryException;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Session\SessionManager;

class Oauth2Service
{
    private LoggerInterface $logger;

    public function __construct(
        private readonly Oauth2ProviderManager $oauth2ProviderManager,
        private readonly SessionManager $sessionManager,
        private readonly LogManager $logManager,
        private readonly CallbackUriBuilder $callbackUriBuilder,
    ) {
        $this->logger = $this->logManager->getLogger(__CLASS__);
    }

    /**
     * Null if the provider cannot be built (logged).
     *
     * @throws SessionNotCreatedException
     * @throws RouteNotFoundException
     */
    public function startAuthorization(
        string $providerId,
        UserScope $scope,
        AuthorizationPurpose $purpose,
        ServerRequestInterface $request
    ): ?string {
        $redirectUri = $this->callbackUriBuilder->build($scope, $purpose, $request);
        $provider = $this->createProvider($providerId, $redirectUri);
        if ($provider === null) {
            return null;
        }
        $authorizationUrl = $provider->getAuthorizationUrl();
        $authorization = new PendingAuthorization(
            $providerId,
            $scope,
            $purpose,
            $redirectUri,
            $provider->getState(),
            $provider->getPkceCode()
        );
        $this->sessionManager->setAndSaveSessionData(SessionManager::SESSION_NAME_FLOW, $authorization->toArray(), $request);

        return $authorizationUrl;
    }

    public function isCallback(array $parameters): bool
    {
        return isset($parameters['code']) || isset($parameters['state']) || isset($parameters['error']);
    }

    /**
     * Matches a callback against the pending authorization of the current session and consumes it,
     * whatever the outcome. Each rejection is logged once.
     *
     * @param list<AuthorizationPurpose> $purposes the purposes the calling endpoint handles
     * @param array<array-key, mixed> $parameters code, state and error of the callback
     * @throws SessionNotCreatedException
     */
    public function resolveCallback(
        ServerRequestInterface $request,
        UserScope $scope,
        array $purposes,
        array $parameters
    ): ?AuthorizationCallback {
        $purpose = count($purposes) === 1 ? $purposes[0] : null;
        if (!isset($request->getCookieParams()[$this->sessionManager->getOAuth2CookieName($request)])) {
            // Also the first, cookie-less hit of a cross-site callback that TYPO3 14 reloads same-site
            $this->logCallbackFailure($scope, $purpose, 'the callback has no OAuth2 session', null, LogLevel::INFO);
            return null;
        }
        $record = $this->sessionManager->getSessionData(SessionManager::SESSION_NAME_FLOW, $request);
        if ($record !== null) {
            $this->sessionManager->setAndSaveSessionData(SessionManager::SESSION_NAME_FLOW, null, $request);
        }
        $authorization = PendingAuthorization::fromArray($record);
        if ($authorization === null) {
            $this->logCallbackFailure($scope, $purpose, 'no authorization is pending', null);
            return null;
        }
        $purpose = $authorization->purpose;
        $providerId = $authorization->providerId;

        $state = $parameters['state'] ?? null;
        if (!is_string($state) || !hash_equals($authorization->state, $state)) {
            $this->logCallbackFailure($scope, $purpose, 'the state does not match the session', $providerId);
            return null;
        }
        if ($authorization->scope !== $scope) {
            $this->logCallbackFailure($scope, $purpose, 'the authorization was started for another scope', $providerId);
            return null;
        }
        if (!in_array($authorization->purpose, $purposes, true)) {
            $this->logCallbackFailure($scope, $purpose, 'the authorization was started for another purpose', $providerId);
            return null;
        }
        $providerIsConfigured = $scope === UserScope::Backend
            ? $this->oauth2ProviderManager->hasBackendProvider($providerId)
            : $this->oauth2ProviderManager->hasFrontendProvider($providerId, $request);
        if (!$providerIsConfigured) {
            $this->logCallbackFailure($scope, $purpose, 'the provider is not configured for the ' . $scope->value, $providerId);
            return null;
        }
        if (($parameters['error'] ?? '') !== '') {
            $this->logCallbackFailure($scope, $purpose, 'the provider returned an error', $providerId, LogLevel::WARNING, [
                'error' => $this->sanitizeErrorParameter($parameters['error'], 100),
                'errorDescription' => $this->sanitizeErrorParameter($parameters['error_description'] ?? '', 200),
            ]);
            return null;
        }
        $code = $parameters['code'] ?? null;
        if (!is_string($code) || $code === '') {
            $this->logCallbackFailure($scope, $purpose, 'the callback has no code', $providerId);
            return null;
        }

        return new AuthorizationCallback($authorization, $code);
    }

    public function buildProviderForCallback(PendingAuthorization $authorization): ?AbstractProvider
    {
        $provider = $this->createProvider($authorization->providerId, $authorization->redirectUri);
        if ($provider !== null && $authorization->pkceCode !== null) {
            $provider->setPkceCode($authorization->pkceCode);
        }
        return $provider;
    }

    /**
     * Keeps the characters RFC 6749 allows for error parameters, see section 4.1.2.1.
     */
    private function sanitizeErrorParameter(mixed $value, int $length): string
    {
        return is_string($value) ? substr((string)preg_replace('/[^\x20\x21\x23-\x5B\x5D-\x7E]/', '', $value), 0, $length) : '';
    }

    /**
     * @param array<string, string> $context
     */
    private function logCallbackFailure(
        UserScope $scope,
        ?AuthorizationPurpose $purpose,
        string $reason,
        ?string $providerId,
        string $level = LogLevel::WARNING,
        array $context = []
    ): void {
        $flow = match ($purpose) {
            AuthorizationPurpose::Login => 'login',
            AuthorizationPurpose::Link => 'linking',
            null => 'callback',
        };
        $this->logger->log(
            $level,
            sprintf('OAuth2 %s %s failed: %s', $scope->value, $flow, $reason),
            array_merge(['provider' => $providerId], $context)
        );
    }

    /**
     * Null if the provider cannot be built (logged).
     *
     * @throws SessionNotCreatedException
     */
    public function buildGetResourceOwnerAuthorizationUrl(
        string $providerId,
        ?string $callbackUrl = null,
        ?ServerRequestInterface $request = null
    ): ?string {
        $provider = $this->createProvider($providerId, $callbackUrl);
        if ($provider === null) {
            return null;
        }
        $authorizationUrl = $provider->getAuthorizationUrl();
        $this->sessionManager->setAndSaveSessionData(
            SessionManager::SESSION_NAME_FLOW,
            [
                'state' => $provider->getState(),
                'pkceCode' => $provider->getPkceCode(),
            ],
            $request
        );

        return $authorizationUrl;
    }

    /**
     * @throws SessionNotCreatedException
     */
    public function buildGetResourceOwnerProvider(
        string $state,
        string $providerId,
        ?string $callbackUrl = null,
        ?ServerRequestInterface $request = null
    ): ?AbstractProvider {
        $flow = $this->sessionManager->getSessionData(SessionManager::SESSION_NAME_FLOW, $request);
        $this->sessionManager->setAndSaveSessionData(SessionManager::SESSION_NAME_FLOW, null, $request);
        if (!is_array($flow) || !is_string($flow['state'] ?? null) || $flow['state'] === '' || $flow['state'] !== $state) {
            return null;
        }

        $provider = $this->createProvider($providerId, $callbackUrl);
        $pkceCode = $flow['pkceCode'] ?? null;
        if ($provider !== null && is_string($pkceCode) && $pkceCode !== '') {
            $provider->setPkceCode($pkceCode);
        }
        return $provider;
    }

    private function createProvider(string $providerId, ?string $callbackUrl): ?AbstractProvider
    {
        try {
            return $this->oauth2ProviderManager->createProvider($providerId, $callbackUrl);
        } catch (DiscoveryException $exception) {
            $this->logger->error('OAuth2 provider discovery failed: ' . $exception->getMessage(), [
                'provider' => $providerId,
            ]);
            return null;
        }
    }

    public function buildGetResourceOwnerAccessToken(AbstractProvider $provider, string $code): ?AccessToken
    {
        try {
            $accessToken = $provider->getAccessToken(
                'authorization_code',
                [
                    'code' => $code,
                ]
            );
            if ($accessToken instanceof AccessToken) {
                return $accessToken;
            }
        } catch (\Exception $e) {
            $this->logger->warning($e->getMessage());
        }
        return null;
    }

    public function getResourceOwner(AbstractProvider $provider, AccessToken $accessToken): ?ResourceOwnerInterface
    {
        $user = null;
        try {
            $user = $provider->getResourceOwner($accessToken);
        } catch (\Exception $e) {
            $this->logger->warning($e->getMessage());
        }
        return $user;
    }
}
