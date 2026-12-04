<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional\Middleware;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Configuration\Features;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Site\Entity\Site;
use Waldhacker\Oauth2Client\Authorization\AuthorizationCallback;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Controller\Frontend\RegistrationController;
use Waldhacker\Oauth2Client\Frontend\RedirectRequestService;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Middleware\Frontend\AfterAuthenticationHandler;
use Waldhacker\Oauth2Client\Middleware\Frontend\BeforeAuthenticationHandler;
use Waldhacker\Oauth2Client\Service\CallbackUriBuilder;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Service\SiteService;
use Waldhacker\Oauth2Client\Session\SessionManager;
use Waldhacker\Oauth2Client\Tests\Functional\AbstractFunctionalTestCase;
use Waldhacker\Oauth2Client\Tests\Functional\InMemoryLogger;

/**
 * A provider callback to the frontend callback slug starts the core login only after it matched
 * the session; any other callback sends the user back to where the flow started.
 */
final class FrontendCallbackTest extends AbstractFunctionalTestCase
{
    private const BASE = 'https://typo3.example.org';
    private const START_PAGE = self::BASE . '/login?logintype=login&oauth2-provider=mock&page=2';

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'oauth2_client' => [
                'providers' => [
                    'mock' => [
                        'label' => 'Mock',
                        'options' => [
                            'clientId' => 'client',
                            'clientSecret' => 'secret',
                            'urlAuthorize' => 'https://idp.example.org/authorize',
                            'urlAccessToken' => 'https://idp.example.org/token',
                            'urlResourceOwnerDetails' => 'https://idp.example.org/userinfo',
                        ],
                    ],
                ],
            ],
        ],
    ];

    private InMemoryLogger $logger;

    private ?ServerRequestInterface $forwardedRequest = null;

    private ?RegistrationController $registrationController = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new InMemoryLogger();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    #[Test]
    public function aMatchingLoginCallbackStartsTheCoreLogin(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle('/_oauth2', ['code' => 'code', 'state' => $state], $cookie);

        self::assertNotNull($this->forwardedRequest);
        self::assertSame(RequestStates::CONTROLLER_LOGIN, $this->forwardedRequest->getAttribute(RequestStates::CONTROLLER_ATTRIBUTE));
        self::assertSame(RequestStates::ACTION_LOGIN_VERIFY, $this->forwardedRequest->getAttribute(RequestStates::ACTION_ATTRIBUTE));
        $callback = $this->forwardedRequest->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE);
        self::assertInstanceOf(AuthorizationCallback::class, $callback);
        self::assertSame('mock', $callback->authorization->providerId);
        self::assertSame(['code' => 'code', 'state' => $state, 'logintype' => 'login'], $this->forwardedRequest->getQueryParams());
        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function aCallbackInTheFormatOfEarlierVersionsWithABadStateIsNoLoginAndNoAuthorizationStart(): void
    {
        [, $cookie] = $this->startLogin();

        $response = $this->handle('/_oauth2', ['logintype' => 'login', 'oauth2-provider' => 'mock', 'code' => 'code', 'state' => 'tampered'], $cookie);

        $this->assertCallbackFailed();
        self::assertSame(self::BASE . '/login?page=2', $response->getHeaderLine('location'));
    }

    #[Test]
    public function aCallbackWithoutCookieSendsTheUserToTheBaseUriAndWritesNothing(): void
    {
        $this->startLogin();
        $sessions = $this->countSessions();

        $response = $this->handle('/_oauth2', ['code' => 'code', 'state' => 'state'], null);

        $this->assertCallbackFailed();
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(self::BASE, $response->getHeaderLine('location'));
        self::assertSame($sessions, $this->countSessions());
        self::assertSame(['info'], array_column($this->logger->records, 'level'));
    }

    #[Test]
    public function aRejectedCallbackRedirectsToTheStartPageAndRemovesTheOAuth2Session(): void
    {
        [$state, $cookie] = $this->startLogin();

        $response = $this->handle('/_oauth2', ['error' => 'access_denied', 'state' => $state], $cookie);

        $this->assertCallbackFailed();
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(self::BASE . '/login?page=2', $response->getHeaderLine('location'));
        self::assertMatchesRegularExpression('/^fe_typo_user_oauth2=deleted;.* Max-Age=0;/', $response->getHeaderLine('Set-Cookie'));
        $sessionManager = new SessionManager();
        self::assertNull($sessionManager->getSessionData(SessionManager::SESSION_NAME_ORIGINAL_REQUEST, $this->createRequest('/', [], $cookie)));
    }

    #[Test]
    public function aRejectedCallbackDoesNotReplayAPostOfTheStartPage(): void
    {
        [, $cookie] = $this->startLogin('POST');

        $response = $this->handle('/_oauth2', ['code' => 'code', 'state' => 'tampered'], $cookie);

        $this->assertCallbackFailed();
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(self::BASE . '/login?page=2', $response->getHeaderLine('location'));
    }

    #[Test]
    public function aRejectedCallbackWithoutStartPageRedirectsToTheBaseUri(): void
    {
        $request = $this->createRequest('/login', ['logintype' => 'login', 'oauth2-provider' => 'mock'], null);
        $sessionManager = new SessionManager();
        $this->service($sessionManager)->startAuthorization('mock', UserScope::Frontend, AuthorizationPurpose::Login, $request);
        $cookie = $this->cookieOf($sessionManager, $request);

        $response = $this->handle('/_oauth2', ['code' => 'code', 'state' => 'tampered'], $cookie);

        self::assertSame(self::BASE, $response->getHeaderLine('location'));
    }

    #[Test]
    public function aMatchingLinkingCallbackReachesTheRegistrationAndNoLogin(): void
    {
        [$state, $cookie] = $this->startLinking();
        $registrationController = $this->createMock(RegistrationController::class);
        $registrationController->expects(self::once())->method('handleRequest')->willReturn(new Response('php://temp', 302));
        $this->registrationController = $registrationController;

        $this->handle('/_oauth2', ['code' => 'code', 'state' => $state, 'logintype' => 'login'], $cookie);

        self::assertNotNull($this->forwardedRequest);
        self::assertSame(RequestStates::CONTROLLER_REGISTRATION, $this->forwardedRequest->getAttribute(RequestStates::CONTROLLER_ATTRIBUTE));
        self::assertSame(RequestStates::ACTION_REGISTRATION_VERIFY, $this->forwardedRequest->getAttribute(RequestStates::ACTION_ATTRIBUTE));
        $callback = $this->forwardedRequest->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE);
        self::assertInstanceOf(AuthorizationCallback::class, $callback);
        self::assertSame(AuthorizationPurpose::Link, $callback->authorization->purpose);
        self::assertArrayNotHasKey('logintype', $this->forwardedRequest->getQueryParams());
    }

    #[Test]
    public function aRejectedLinkingCallbackReturnsToThePluginPageWithoutRegistration(): void
    {
        [, $cookie] = $this->startLinking();
        $registrationController = $this->createMock(RegistrationController::class);
        $registrationController->expects(self::never())->method('handleRequest');
        $this->registrationController = $registrationController;

        $response = $this->handle('/_oauth2', ['code' => 'code', 'state' => 'tampered'], $cookie);

        $this->assertCallbackFailed();
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(self::BASE . '/account', $response->getHeaderLine('location'));
    }

    #[Test]
    public function theSubRequestOfAFinishedLoginIsNoCallback(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle('/_oauth2', ['logintype' => 'login', 'code' => 'code', 'state' => $state], $cookie, RequestStates::ACTION_LOGIN_DONE);

        self::assertNotNull($this->forwardedRequest);
        self::assertNull($this->forwardedRequest->getAttribute(RequestStates::CONTROLLER_ATTRIBUTE));
        self::assertNull($this->forwardedRequest->getAttribute(RequestStates::ACTION_ATTRIBUTE));
        self::assertNull($this->forwardedRequest->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE));
    }

    #[Test]
    public function aCodeOnAnotherPageIsNoCallback(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle('/news', ['code' => 'code', 'state' => $state], $cookie);

        self::assertNotNull($this->forwardedRequest);
        self::assertNull($this->forwardedRequest->getAttribute(RequestStates::CONTROLLER_ATTRIBUTE));
        self::assertSame([], $this->logger->records);
    }

    private function assertCallbackFailed(): void
    {
        self::assertNotNull($this->forwardedRequest);
        self::assertSame(RequestStates::CONTROLLER_LOGIN, $this->forwardedRequest->getAttribute(RequestStates::CONTROLLER_ATTRIBUTE));
        self::assertSame(RequestStates::ACTION_CALLBACK_FAILED, $this->forwardedRequest->getAttribute(RequestStates::ACTION_ATTRIBUTE));
        self::assertNull($this->forwardedRequest->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE));
        self::assertArrayNotHasKey('logintype', $this->forwardedRequest->getQueryParams());
    }

    /**
     * The login start of the felogin page: stores the start page and the pending authorization.
     *
     * @return array{string, string}
     */
    private function startLogin(string $method = 'GET'): array
    {
        $request = $this->createRequest('/login', ['logintype' => 'login', 'oauth2-provider' => 'mock', 'page' => '2'], null, $method);
        $sessionManager = new SessionManager();
        $redirectRequestService = new RedirectRequestService(new SiteService(), new Features());
        $sessionManager->setAndSaveSessionData(
            SessionManager::SESSION_NAME_ORIGINAL_REQUEST,
            $redirectRequestService->buildOriginalRequestData($request, true),
            $request
        );
        $url = (string)$this->service($sessionManager)->startAuthorization('mock', UserScope::Frontend, AuthorizationPurpose::Login, $request);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $authorization);

        return [(string)$authorization['state'], $this->cookieOf($sessionManager, $request)];
    }

    /**
     * The link button of the manage providers plugin: the plugin page stored the return target before.
     *
     * @return array{string, string}
     */
    private function startLinking(): array
    {
        $request = $this->createRequest('/account', ['tx_oauth2client' => ['action' => 'authorize'], 'oauth2-provider' => 'mock'], null);
        $sessionManager = new SessionManager();
        $sessionManager->setAndSaveSessionData(
            SessionManager::SESSION_NAME_ORIGINAL_REQUEST,
            (new RedirectRequestService(new SiteService(), new Features()))->buildOriginalRequestData($this->createRequest('/account', [], null)),
            $request
        );
        $url = (string)$this->service($sessionManager)->startAuthorization('mock', UserScope::Frontend, AuthorizationPurpose::Link, $request);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $authorization);

        return [(string)$authorization['state'], $this->cookieOf($sessionManager, $request)];
    }

    /**
     * Runs the request through both OAuth2 middlewares; the page itself is never rendered for a callback.
     *
     * @param array<string, mixed> $queryParameters
     */
    private function handle(string $path, array $queryParameters, ?string $cookie, ?string $action = null): ResponseInterface
    {
        $this->forwardedRequest = null;
        $request = $this->createRequest($path, $queryParameters, $cookie);
        if ($action !== null) {
            $request = $request->withAttribute(RequestStates::ACTION_ATTRIBUTE, $action);
        }
        $sessionManager = new SessionManager();
        $siteService = new SiteService();
        $redirectRequestService = new RedirectRequestService($siteService, new Features());
        $before = new BeforeAuthenticationHandler($sessionManager, $siteService, new RequestStates(), $redirectRequestService, $this->service($sessionManager));
        $after = new AfterAuthenticationHandler(
            $this->registrationController ?? self::createStub(RegistrationController::class),
            $sessionManager,
            $siteService,
            new RequestStates(),
            $redirectRequestService,
            $this->get(Context::class),
            $this->get(ResponseFactoryInterface::class)
        );
        $page = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response('php://temp', 200, ['X-Page' => 'rendered']);
            }
        };

        return $before->process($request, new class ($this, $after, $page) implements RequestHandlerInterface {
            public function __construct(
                private readonly FrontendCallbackTest $test,
                private readonly AfterAuthenticationHandler $after,
                private readonly RequestHandlerInterface $page,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->test->capture($request);
                return $this->after->process($request, $this->page);
            }
        });
    }

    /**
     * @internal called by the request handler of handle()
     */
    public function capture(ServerRequestInterface $request): void
    {
        $this->forwardedRequest = $request;
    }

    private function service(SessionManager $sessionManager): Oauth2Service
    {
        $logManager = self::createStub(LogManager::class);
        $logManager->method('getLogger')->willReturn($this->logger);
        return new Oauth2Service($this->get(Oauth2ProviderManager::class), $sessionManager, $logManager, $this->get(CallbackUriBuilder::class));
    }

    private function cookieOf(SessionManager $sessionManager, ServerRequestInterface $request): string
    {
        $setCookie = $sessionManager->appendOAuth2CookieToResponse(new Response(), $request)->getHeaderLine('Set-Cookie');
        return explode('=', explode(';', $setCookie)[0], 2)[1];
    }

    /**
     * @param array<string, mixed> $queryParameters
     */
    private function createRequest(string $path, array $queryParameters, ?string $cookie, string $method = 'GET'): ServerRequestInterface
    {
        $site = new Site('main', 1, [
            'base' => self::BASE . '/',
            'enabled_oauth2_providers' => 'mock',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
            ],
        ]);
        $serverParams = ['HTTP_HOST' => 'typo3.example.org', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1', 'SCRIPT_NAME' => '/index.php'];
        $uri = self::BASE . $path . ($queryParameters === [] ? '' : '?' . http_build_query($queryParameters));
        $request = (new ServerRequest($uri, $method, null, [], $serverParams))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams($serverParams))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->withQueryParams($queryParameters);
        if ($method === 'POST') {
            $request = $request->withParsedBody(['user' => '', 'pass' => '']);
        }
        if ($cookie !== null) {
            $request = $request->withCookieParams(['fe_typo_user_oauth2' => $cookie]);
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $request;
    }

    private function countSessions(): int
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable('fe_sessions')->count('*', 'fe_sessions', []);
    }
}
