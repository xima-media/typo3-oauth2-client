<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Authentication;

use Doctrine\DBAL\Exception;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\AbstractAuthenticationService;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Http\ServerRequestFactory;
use TYPO3\CMS\Core\Session\Backend\Exception\SessionNotCreatedException;
use Waldhacker\Oauth2Client\Backend\LoginProvider\Oauth2LoginProvider;
use Waldhacker\Oauth2Client\Events\BackendUserLookupEvent;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Session\SessionManager;

class BackendAuthenticationService extends AbstractAuthenticationService
{
    private ?ResourceOwnerInterface $remoteUser = null;
    private string $action = '';

    public function __construct(
        private readonly Oauth2ProviderManager $oauth2ProviderManager,
        private readonly Oauth2Service $oauth2Service,
        private readonly SessionManager $sessionManager,
        private readonly IdentityService $identityService,
        private readonly UriBuilder $uriBuilder,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * @return ?array
     * @throws Exception
     * @throws ImmediateResponseException
     * @throws RouteNotFoundException
     * @throws SessionNotCreatedException
     */
    public function getUser(): ?array
    {
        $request = $this->getRequest();
        if ($this->login['status'] !== 'login') {
            return null;
        }

        $getParameters = $request->getQueryParams();
        $postParameters = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];

        $loginProvider = $getParameters['loginProvider'] ?? null;
        if ($loginProvider !== Oauth2LoginProvider::PROVIDER_ID) {
            return null;
        }

        $code = (string)($getParameters['code'] ?? '');
        $state = (string)($getParameters['state'] ?? '');
        $providerIdFromPost = (string)($postParameters['oauth2-provider'] ?? '');
        $providerIdFromGet = (string)($getParameters['oauth2-provider'] ?? '');

        $this->action = !empty($providerIdFromPost) && empty($code) && empty($state)
            ? 'authorize'
            : (!empty($providerIdFromGet) && !empty($code) && !empty($state) ? 'verify' : 'invalid');

        if ($this->action === 'authorize') {
            $this->authorize($providerIdFromPost, $request);
        }
        if ($this->action === 'verify') {
            return $this->verify($providerIdFromGet, $code, $state, $request);
        }
        if ($this->action === 'invalid' && $providerIdFromGet !== '') {
            $this->logLoginFailure('the callback has no code or state', $providerIdFromGet);
        }

        $this->sessionManager->removeSessionData($request);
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
     * @throws RouteNotFoundException
     * @throws SessionNotCreatedException
     */
    private function authorize(string $providerId, ServerRequestInterface $request): void
    {
        // no oauth2 login at all or invalid provider
        if (empty($providerId) || !$this->oauth2ProviderManager->hasBackendProvider($providerId)) {
            $this->sessionManager->removeSessionData($request);
            return;
        }

        $authorizationUrl = $this->oauth2Service->buildGetResourceOwnerAuthorizationUrl(
            $providerId,
            $this->buildCallbackUri($providerId),
            $request
        );

        $response = $this->responseFactory->createResponse(302)->withHeader('location', $authorizationUrl);
        $response = $this->sessionManager->appendOAuth2CookieToResponse($response, $request);
        throw new ImmediateResponseException($response, 1643006821);
    }

    /**
     * @throws RouteNotFoundException
     * @throws SessionNotCreatedException
     * @throws Exception
     */
    private function verify(string $providerId, string $code, string $state, ServerRequestInterface $request): ?array
    {
        if (
            empty($providerId)
            || empty($code)
            || empty($state)
            || !$this->oauth2ProviderManager->hasBackendProvider($providerId)
        ) {
            $this->logLoginFailure('the provider is not configured for the backend', $providerId);
            $this->sessionManager->removeSessionData($request);
            return null;
        }

        $provider = $this->oauth2Service->buildGetResourceOwnerProvider(
            $state,
            $providerId,
            $this->buildCallbackUri($providerId),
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
        $typo3User = $this->identityService->findUser(UserScope::Backend, $providerId, $remoteId);

        /** @var BackendUserLookupEvent $userLookupEvent */
        $userLookupEvent = $this->eventDispatcher->dispatch(new BackendUserLookupEvent(
            $providerId,
            $provider,
            $accessToken,
            $this->remoteUser,
            $typo3User,
            $request
        ));
        $typo3User = $userLookupEvent->getTypo3User();

        if ($typo3User === null) {
            $this->logLoginFailure('no enabled backend user is linked to the remote user', $providerId, $remoteId);
            unset($this->remoteUser);
        }

        return $typo3User;
    }

    private function logLoginFailure(string $reason, string $providerId, ?string $remoteId = null): void
    {
        $this->logger?->warning('OAuth2 backend login failed: ' . $reason, [
            'provider' => $providerId,
            'remoteId' => $remoteId,
        ]);
    }

    /**
     * @throws RouteNotFoundException
     */
    private function buildCallbackUri(string $providerId): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute('login', [
            'loginProvider' => Oauth2LoginProvider::PROVIDER_ID,
            'oauth2-provider' => $providerId,
            // TYPO3\CMS\Core\Authentication\BackendUserAuthentication->formfield_status
            'login_status' => 'login',
            'commandLI' => 'attempt',
        ], UriBuilder::ABSOLUTE_URL);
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
