<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Service;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Session\Backend\Exception\SessionNotCreatedException;
use Waldhacker\Oauth2Client\Exception\DiscoveryException;
use Waldhacker\Oauth2Client\Session\SessionManager;

class Oauth2Service
{
    private LoggerInterface $logger;

    public function __construct(
        private readonly Oauth2ProviderManager $oauth2ProviderManager,
        private readonly SessionManager $sessionManager,
        private readonly LogManager $logManager,
    ) {
        $this->logger = $this->logManager->getLogger(__CLASS__);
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
