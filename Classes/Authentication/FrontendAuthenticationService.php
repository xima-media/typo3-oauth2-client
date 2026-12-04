<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Authentication;

use Doctrine\DBAL\Exception;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\AbstractAuthenticationService;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Http\ServerRequestFactory;
use TYPO3\CMS\Core\Session\Backend\Exception\SessionNotCreatedException;
use TYPO3\CMS\Core\Site\Entity\Site;
use Waldhacker\Oauth2Client\Events\FrontendUserLookupEvent;
use Waldhacker\Oauth2Client\Exception\MissingConfigurationException;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\CallbackUriBuilder;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Service\SiteService;
use Waldhacker\Oauth2Client\Session\SessionManager;

class FrontendAuthenticationService extends AbstractAuthenticationService
{
    private ?ResourceOwnerInterface $remoteUser = null;
    private string $action = '';

    public function __construct(
        private readonly Oauth2ProviderManager $oauth2ProviderManager,
        private readonly Oauth2Service $oauth2Service,
        private readonly SessionManager $sessionManager,
        private readonly IdentityService $identityService,
        private readonly SiteService $siteService,
        private readonly CallbackUriBuilder $callbackUriBuilder,
        private readonly RequestStates $requestStates,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * @return array|null
     * @throws Exception
     * @throws ImmediateResponseException
     * @throws MissingConfigurationException
     * @throws SessionNotCreatedException
     */
    public function getUser(): ?array
    {
        $request = $this->getRequest();
        $providerId = (string)$request->getAttribute('oauth2.requestedProvider', '');
        $isLoginController = $this->requestStates->isCurrentController(RequestStates::CONTROLLER_LOGIN, $request);

        $this->action = $isLoginController
            && $this->requestStates->isCurrentAction(RequestStates::ACTION_LOGIN_AUTHORIZE, $request)
            ? 'authorize'
            : (
                $isLoginController
                && $this->requestStates->isCurrentAction(RequestStates::ACTION_LOGIN_VERIFY, $request)
                ? 'verify'
                : 'invalid'
            );

        if ($this->action === 'authorize') {
            $this->authorize($providerId, $request);
        }
        if ($this->action === 'verify') {
            $code = (string)$request->getAttribute('oauth2.code', '');
            $state = (string)$request->getAttribute('oauth2.state', '');
            return $this->verify($providerId, $code, $state, $request);
        }

        return null;
    }

    public function authUser(): int
    {
        if ($this->action !== 'verify') {
            return 100;
        }

        if ($this->remoteUser instanceof ResourceOwnerInterface) {
            return 200;
        }

        return -100;
    }

    public function processLoginData(array &$loginData): bool
    {
        $loginData['uname'] = $loginData['uname'] ?? '';
        $loginData['uident'] = $loginData['uident'] ?? '';

        return true;
    }

    /**
     * @throws ImmediateResponseException
     * @throws SessionNotCreatedException
     */
    private function authorize(string $providerId, ServerRequestInterface $request): void
    {
        // no oauth2 login at all or invalid provider
        if (empty($providerId) || !$this->oauth2ProviderManager->hasFrontendProvider($providerId)) {
            $this->sessionManager->removeSessionData($request);
            return;
        }

        $authorizationUrl = $this->oauth2Service->buildGetResourceOwnerAuthorizationUrl(
            $providerId,
            $this->buildCallbackUri($providerId, $request),
            $request
        );
        if ($authorizationUrl === null) {
            $this->sessionManager->removeSessionData($request);
            return;
        }

        $response = $this->responseFactory->createResponse(302)->withHeader('location', $authorizationUrl);
        $response = $this->sessionManager->appendOAuth2CookieToResponse($response, $request);
        throw new ImmediateResponseException($response, 1643006821);
    }

    /**
     * @throws MissingConfigurationException
     * @throws Exception
     * @throws SessionNotCreatedException
     */
    private function verify(string $providerId, string $code, string $state, ServerRequestInterface $request): ?array
    {
        if (empty($providerId) || !$this->oauth2ProviderManager->hasFrontendProvider($providerId)) {
            $this->logLoginFailure('the provider is not configured for the frontend', $providerId);
            return null;
        }
        if (empty($code) || empty($state)) {
            $this->logLoginFailure('the callback has no code or state', $providerId);
            return null;
        }

        $provider = $this->oauth2Service->buildGetResourceOwnerProvider(
            $state,
            $providerId,
            $this->buildCallbackUri($providerId, $request),
            $request
        );
        if ($provider === null) {
            $this->logLoginFailure('the state does not match the session', $providerId);
            return null;
        }
        $accessToken = $this->oauth2Service->buildGetResourceOwnerAccessToken(
            $provider,
            $code
        );
        if ($accessToken === null) {
            $this->logLoginFailure('the access token request failed', $providerId);
            return null;
        }
        $this->remoteUser = $this->oauth2Service->getResourceOwner($provider, $accessToken);

        if ($this->remoteUser === null) {
            $this->logLoginFailure('the resource owner request failed', $providerId);
            return null;
        }
        $remoteId = (string)$this->remoteUser->getId();

        /** @var Site|null $site */
        $site = $this->siteService->getSite();
        $language = $this->siteService->getLanguage();
        if ($site === null || $language === null) {
            $this->logLoginFailure('the request has no site or language', $providerId, $remoteId);
            return null;
        }
        $siteConfiguration = $site->getConfiguration();
        $languageConfiguration = $language->toArray();
        $storagePid = empty($languageConfiguration['oauth2_storage_pid'])
                      ? ($siteConfiguration['oauth2_storage_pid'] ?? null)
                      : $languageConfiguration['oauth2_storage_pid'];

        if (empty($storagePid)) {
            throw new MissingConfigurationException(
                'Missing storage pid configuration for frontend users.
                 Please set a storage folder in your site configuration.',
                1646040939
            );
        }

        $typo3User = $this->identityService->findUser(UserScope::Frontend, $providerId, $remoteId, (int)$storagePid);

        /** @var FrontendUserLookupEvent $userLookupEvent */
        $userLookupEvent = $this->eventDispatcher->dispatch(
            new FrontendUserLookupEvent(
                $providerId,
                $provider,
                $accessToken,
                $this->remoteUser,
                $typo3User,
                $site,
                $language
            )
        );
        $typo3User = $userLookupEvent->getTypo3User();

        if ($typo3User === null) {
            $this->logLoginFailure('no enabled frontend user in the storage folder is linked to the remote user', $providerId, $remoteId);
            unset($this->remoteUser);
        }

        return $typo3User;
    }

    private function logLoginFailure(string $reason, string $providerId, ?string $remoteId = null): void
    {
        $this->logger?->warning('OAuth2 frontend login failed: ' . $reason, [
            'provider' => $providerId,
            'remoteId' => $remoteId,
        ]);
    }

    private function buildCallbackUri(string $providerId, ServerRequestInterface $request): string
    {
        return $this->callbackUriBuilder->buildFrontendLoginUri($providerId, $request);
    }

    private function getRequest(): ServerRequestInterface
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? ServerRequestFactory::fromGlobals();
        if (!($request instanceof ServerRequestInterface)) {
            throw new \InvalidArgumentException(
                sprintf('Request must implement "%s"', ServerRequestInterface::class),
                1643446001
            );
        }
        return $request;
    }
}
