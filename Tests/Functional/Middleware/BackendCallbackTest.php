<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional\Middleware;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Log\LogManager;
use Waldhacker\Oauth2Client\Authorization\AuthorizationCallback;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Backend\LoginProvider\Oauth2LoginProvider;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Middleware\Backend\BeforeAuthenticationHandler;
use Waldhacker\Oauth2Client\Service\CallbackUriBuilder;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Session\SessionManager;
use Waldhacker\Oauth2Client\Tests\Functional\AbstractFunctionalTestCase;
use Waldhacker\Oauth2Client\Tests\Functional\InMemoryLogger;

/**
 * A provider callback to the backend login reaches the core login only after it matched the session.
 */
final class BackendCallbackTest extends AbstractFunctionalTestCase
{
    private const HOST = 'typo3.example.org';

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
                    'other' => [
                        'label' => 'Other',
                        'options' => [
                            'clientId' => 'client',
                            'clientSecret' => 'secret',
                            'urlAuthorize' => 'https://other.example.org/authorize',
                            'urlAccessToken' => 'https://other.example.org/token',
                            'urlResourceOwnerDetails' => 'https://other.example.org/userinfo',
                        ],
                    ],
                ],
            ],
        ],
    ];

    private InMemoryLogger $logger;

    private ?ServerRequestInterface $forwardedRequest = null;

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
    public function aMatchingCallbackStartsTheCoreLogin(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle(['code' => 'code', 'state' => $state], $cookie);

        $callback = $this->forwardedRequest?->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE);
        self::assertInstanceOf(AuthorizationCallback::class, $callback);
        self::assertSame('mock', $callback->authorization->providerId);
        self::assertSame('code', $callback->code);
        self::assertSame([
            'code' => 'code',
            'state' => $state,
            'loginProvider' => Oauth2LoginProvider::PROVIDER_ID,
            'commandLI' => 'attempt',
            'login_status' => 'login',
        ], $this->forwardedRequest?->getQueryParams());
        self::assertSame($this->forwardedRequest, $GLOBALS['TYPO3_REQUEST']);
        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function theProviderOfTheSessionDecidesNotTheOneInTheCallback(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle(['oauth2-provider' => 'other', 'code' => 'code', 'state' => $state], $cookie);

        $callback = $this->forwardedRequest?->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE);
        self::assertInstanceOf(AuthorizationCallback::class, $callback);
        self::assertSame('mock', $callback->authorization->providerId);
    }

    #[Test]
    public function aTamperedStateReportsAFailedLoginWithoutStartingIt(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle(['code' => 'code', 'state' => 'tampered'], $cookie);

        $this->assertLoginFailedWithoutAttempt();
        self::assertCount(1, $this->logger->records);
        self::assertSame('OAuth2 backend login failed: the state does not match the session', $this->logger->records[0]['message']);

        // The pending authorization is gone, so the untouched callback fails as well
        $this->handle(['code' => 'code', 'state' => $state], $cookie);
        $this->assertLoginFailedWithoutAttempt();
    }

    #[Test]
    public function aCallbackInTheFormatOfEarlierVersionsWithABadStateDoesNotStartTheCoreLogin(): void
    {
        [, $cookie] = $this->startLogin();

        $this->handle([
            'loginProvider' => Oauth2LoginProvider::PROVIDER_ID,
            'oauth2-provider' => 'mock',
            'login_status' => 'login',
            'commandLI' => 'attempt',
            'code' => 'code',
            'state' => 'tampered',
        ], $cookie);

        $this->assertLoginFailedWithoutAttempt();
    }

    #[Test]
    public function aCallbackInTheFormatOfEarlierVersionsLogsIn(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle([
            'loginProvider' => Oauth2LoginProvider::PROVIDER_ID,
            'oauth2-provider' => 'mock',
            'login_status' => 'login',
            'commandLI' => 'attempt',
            'code' => 'code',
            'state' => $state,
        ], $cookie);

        self::assertInstanceOf(AuthorizationCallback::class, $this->forwardedRequest?->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE));
        self::assertSame('login', $this->forwardedRequest?->getQueryParams()['login_status'] ?? null);
    }

    #[Test]
    public function anErrorFromTheProviderReportsAFailedLogin(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle(['error' => 'access_denied', 'state' => $state], $cookie);

        $this->assertLoginFailedWithoutAttempt();
        self::assertSame('OAuth2 backend login failed: the provider returned an error', $this->logger->records[0]['message'] ?? null);
    }

    #[Test]
    public function aCallbackWithoutOAuth2CookieWritesNothing(): void
    {
        $this->startLogin();
        $sessions = $this->countSessions();

        $this->handle(['code' => 'code', 'state' => 'state'], null);

        $this->assertLoginFailedWithoutAttempt();
        self::assertSame($sessions, $this->countSessions());
        self::assertSame(['info'], array_column($this->logger->records, 'level'));
    }

    #[Test]
    public function otherRequestsPassUnchanged(): void
    {
        [$state, $cookie] = $this->startLogin();

        $this->handle(['loginProvider' => Oauth2LoginProvider::PROVIDER_ID], $cookie);
        self::assertSame(['loginProvider' => Oauth2LoginProvider::PROVIDER_ID], $this->forwardedRequest?->getQueryParams());

        $this->handle(['code' => 'code', 'state' => $state], $cookie, 'main');
        self::assertSame(['code' => 'code', 'state' => $state], $this->forwardedRequest?->getQueryParams());
        self::assertNull($this->forwardedRequest?->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE));
        self::assertSame([], $this->logger->records);
    }

    private function assertLoginFailedWithoutAttempt(): void
    {
        self::assertNotNull($this->forwardedRequest);
        self::assertNull($this->forwardedRequest->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE));
        $queryParameters = $this->forwardedRequest->getQueryParams();
        self::assertArrayNotHasKey('login_status', $queryParameters);
        self::assertSame('attempt', $queryParameters['commandLI'] ?? null);
        self::assertSame(Oauth2LoginProvider::PROVIDER_ID, $queryParameters['loginProvider'] ?? null);
    }

    /**
     * @return array{string, string}
     */
    private function startLogin(): array
    {
        $request = $this->createRequest([], null);
        $sessionManager = new SessionManager();
        $url = (string)$this->service($sessionManager)->startAuthorization('mock', UserScope::Backend, AuthorizationPurpose::Login, $request);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $authorization);
        $setCookie = $sessionManager->appendOAuth2CookieToResponse(new Response(), $request)->getHeaderLine('Set-Cookie');

        return [(string)$authorization['state'], explode('=', explode(';', $setCookie)[0], 2)[1]];
    }

    /**
     * @param array<string, string> $queryParameters
     */
    private function handle(array $queryParameters, ?string $cookie, string $route = 'login'): void
    {
        $this->forwardedRequest = null;
        $request = $this->createRequest($queryParameters, $cookie)
            ->withAttribute('route', new Route('/' . $route, ['_identifier' => $route]));
        $subject = new BeforeAuthenticationHandler($this->service(new SessionManager()));
        $subject->process($request, new class ($this) implements RequestHandlerInterface {
            public function __construct(private readonly BackendCallbackTest $test) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->test->capture($request);
                return new Response();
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

    /**
     * @param array<string, string> $queryParameters
     */
    private function createRequest(array $queryParameters, ?string $cookie): ServerRequestInterface
    {
        $serverParams = ['HTTP_HOST' => self::HOST, 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1', 'SCRIPT_NAME' => '/typo3/index.php'];
        $request = (new ServerRequest('https://' . self::HOST . '/typo3/login', 'GET', null, [], $serverParams))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams($serverParams))
            ->withQueryParams($queryParameters);
        if ($cookie !== null) {
            $request = $request->withCookieParams(['be_typo_user_oauth2' => $cookie]);
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $request;
    }

    private function countSessions(): int
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable('be_sessions')->count('*', 'be_sessions', []);
    }
}
