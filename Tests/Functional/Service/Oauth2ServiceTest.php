<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional\Service;

use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Site\Entity\Site;
use Waldhacker\Oauth2Client\Authorization\AuthorizationCallback;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Authorization\PendingAuthorization;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\CallbackUriBuilder;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Session\SessionManager;
use Waldhacker\Oauth2Client\Tests\Functional\AbstractFunctionalTestCase;
use Waldhacker\Oauth2Client\Tests\Functional\InMemoryLogger;

/**
 * Authorization and callback of a provider configured by its issuer, with every
 * HTTP request answered by a handler in the TYPO3 HTTP configuration. Start and
 * callback are separate requests that share nothing but the OAuth2 cookie.
 */
final class Oauth2ServiceTest extends AbstractFunctionalTestCase
{
    private const ISSUER = 'https://idp.example.org/application/o/typo3/';
    private const HOST = 'typo3.example.org';

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'oauth2_client' => [
                'providers' => [
                    'oidc' => [
                        'label' => 'OIDC',
                        'issuer' => self::ISSUER,
                        'options' => [
                            'clientId' => 'client',
                            'clientSecret' => 'secret',
                        ],
                    ],
                ],
            ],
        ],
    ];

    /**
     * @var list<RequestInterface>
     */
    private array $requests = [];

    private bool $idpReachable = true;

    private InMemoryLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new InMemoryLogger();
        $this->get(CacheManager::class)->getCache('oauth2_client')->flush();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['oauth2_client_test'] = fn(callable $handler): \Closure => function (RequestInterface $request) {
            $this->requests[] = $request;
            if (!$this->idpReachable) {
                return Create::promiseFor(new Response('php://temp', 503));
            }
            $response = new Response();
            $response->getBody()->write(json_encode(match ($request->getUri()->getPath()) {
                '/application/o/typo3/.well-known/openid-configuration' => [
                    'issuer' => self::ISSUER,
                    'authorization_endpoint' => 'https://idp.example.org/application/o/authorize/',
                    'token_endpoint' => 'https://idp.example.org/application/o/token/',
                    'userinfo_endpoint' => 'https://idp.example.org/application/o/userinfo/',
                ],
                '/application/o/token/' => ['access_token' => 'access-token', 'token_type' => 'Bearer', 'expires_in' => 300],
                default => [],
            }, JSON_THROW_ON_ERROR));
            return Create::promiseFor($response->withHeader('Content-Type', 'application/json'));
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['oauth2_client_test'], $GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    public static function flowDataProvider(): \Generator
    {
        yield 'backend login' => [UserScope::Backend, AuthorizationPurpose::Login, 'https://typo3.example.org/typo3/login'];
        yield 'backend linking' => [UserScope::Backend, AuthorizationPurpose::Link, 'https://typo3.example.org/typo3/oauth2/callback/handle'];
        yield 'frontend login' => [UserScope::Frontend, AuthorizationPurpose::Login, 'https://typo3.example.org/de/_oauth2'];
        yield 'frontend linking' => [UserScope::Frontend, AuthorizationPurpose::Link, 'https://typo3.example.org/de/_oauth2'];
    }

    #[Test]
    #[DataProvider('flowDataProvider')]
    public function theTokenRequestSendsTheRedirectUriOfTheAuthorizationRequest(UserScope $scope, AuthorizationPurpose $purpose, string $redirectUri): void
    {
        [$authorization, $cookie] = $this->start($scope, $purpose);
        self::assertSame($redirectUri, $authorization['redirect_uri']);

        $callback = $this->resolve($cookie, $scope, [$purpose], ['code' => 'code', 'state' => $authorization['state']]);
        self::assertInstanceOf(AuthorizationCallback::class, $callback);
        self::assertSame('code', $callback->code);
        self::assertSame($purpose, $callback->authorization->purpose);
        $provider = $this->service()->buildProviderForCallback($callback->authorization);
        self::assertNotNull($provider);
        self::assertNotNull($this->service()->buildGetResourceOwnerAccessToken($provider, $callback->code));

        parse_str((string)$this->lastRequest('/application/o/token/')->getBody(), $tokenParameters);
        self::assertSame($redirectUri, $tokenParameters['redirect_uri'] ?? null);
        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function theCodeVerifierOfTheAuthorizationIsSentWithTheTokenRequest(): void
    {
        [$authorization, $cookie] = $this->start(UserScope::Backend, AuthorizationPurpose::Login);
        self::assertStringStartsWith('https://idp.example.org/application/o/authorize/?', $authorization['url']);
        self::assertSame('S256', $authorization['code_challenge_method'] ?? null);

        $callback = $this->resolve($cookie, UserScope::Backend, [AuthorizationPurpose::Login], ['code' => 'code', 'state' => $authorization['state']]);
        self::assertNotNull($callback);
        $provider = $this->service()->buildProviderForCallback($callback->authorization);
        self::assertNotNull($provider);
        self::assertNotNull($this->service()->buildGetResourceOwnerAccessToken($provider, 'code'));

        parse_str((string)$this->lastRequest('/application/o/token/')->getBody(), $tokenParameters);
        $codeVerifier = (string)($tokenParameters['code_verifier'] ?? '');
        self::assertSame(
            $authorization['code_challenge'],
            rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=')
        );
    }

    #[Test]
    public function theStateIsUsedOnce(): void
    {
        [$authorization, $cookie] = $this->start(UserScope::Backend, AuthorizationPurpose::Login);
        $parameters = ['code' => 'code', 'state' => $authorization['state']];

        self::assertNotNull($this->resolve($cookie, UserScope::Backend, [AuthorizationPurpose::Login], $parameters));
        self::assertNull($this->resolve($cookie, UserScope::Backend, [AuthorizationPurpose::Login], $parameters));
        $this->assertOneWarning('OAuth2 backend login failed: no authorization is pending', ['provider' => null]);
    }

    public static function rejectedCallbackDataProvider(): \Generator
    {
        yield 'tampered state' => [UserScope::Backend, [AuthorizationPurpose::Login], ['state' => 'tampered'], 'OAuth2 backend login failed: the state does not match the session'];
        yield 'missing state' => [UserScope::Backend, [AuthorizationPurpose::Login], ['state' => null], 'OAuth2 backend login failed: the state does not match the session'];
        yield 'missing code' => [UserScope::Backend, [AuthorizationPurpose::Login], ['code' => null], 'OAuth2 backend login failed: the callback has no code'];
        yield 'login state at the linking callback' => [UserScope::Backend, [AuthorizationPurpose::Link], [], 'OAuth2 backend login failed: the authorization was started for another purpose'];
    }

    /**
     * @param list<AuthorizationPurpose> $purposes
     * @param array<string, ?string> $parameterOverrides
     */
    #[Test]
    #[DataProvider('rejectedCallbackDataProvider')]
    public function aRejectedCallbackConsumesThePendingAuthorizationAndLogsOneWarning(UserScope $scope, array $purposes, array $parameterOverrides, string $message): void
    {
        [$authorization, $cookie] = $this->start(UserScope::Backend, AuthorizationPurpose::Login);
        $parameters = array_filter(array_replace(['code' => 'code', 'state' => $authorization['state']], $parameterOverrides));

        self::assertNull($this->resolve($cookie, $scope, $purposes, $parameters));

        $this->assertOneWarning($message, ['provider' => 'oidc']);
        self::assertNull($this->resolve($cookie, UserScope::Backend, [AuthorizationPurpose::Login], ['code' => 'code', 'state' => $authorization['state']]));
    }

    #[Test]
    public function aRecordOfTheOtherScopeIsRejected(): void
    {
        $request = $this->createRequest(UserScope::Frontend);
        $sessionManager = new SessionManager();
        $record = new PendingAuthorization('oidc', UserScope::Backend, AuthorizationPurpose::Login, 'https://typo3.example.org/typo3/login', 'state');
        $sessionManager->setAndSaveSessionData(SessionManager::SESSION_NAME_FLOW, $record->toArray(), $request);
        $cookie = $this->cookieOf($sessionManager, $request);

        self::assertNull($this->resolve($cookie, UserScope::Frontend, [AuthorizationPurpose::Login], ['code' => 'code', 'state' => 'state']));

        $this->assertOneWarning('OAuth2 frontend login failed: the authorization was started for another scope', ['provider' => 'oidc']);
    }

    #[Test]
    public function aCallbackForAProviderNoLongerConfiguredIsRejected(): void
    {
        [$authorization, $cookie] = $this->start(UserScope::Backend, AuthorizationPurpose::Login);
        $providerManager = self::createStub(Oauth2ProviderManager::class);
        $providerManager->method('hasBackendProvider')->willReturn(false);

        $callback = $this->service($providerManager)->resolveCallback(
            $this->createRequest(UserScope::Backend, $cookie),
            UserScope::Backend,
            [AuthorizationPurpose::Login],
            ['code' => 'code', 'state' => $authorization['state']]
        );

        self::assertNull($callback);
        $this->assertOneWarning('OAuth2 backend login failed: the provider is not configured for the backend', ['provider' => 'oidc']);
    }

    #[Test]
    public function anErrorFromTheProviderIsLoggedSanitized(): void
    {
        [$authorization, $cookie] = $this->start(UserScope::Frontend, AuthorizationPurpose::Link);

        $callback = $this->resolve($cookie, UserScope::Frontend, [AuthorizationPurpose::Login, AuthorizationPurpose::Link], [
            'state' => $authorization['state'],
            'error' => "access_denied\n\"\\<script>",
            'error_description' => str_repeat('x', 300),
        ]);

        self::assertNull($callback);
        $this->assertOneWarning('OAuth2 frontend linking failed: the provider returned an error', [
            'provider' => 'oidc',
            'error' => 'access_denied<script>',
            'errorDescription' => str_repeat('x', 200),
        ]);
        self::assertNull($this->resolve($cookie, UserScope::Frontend, [AuthorizationPurpose::Link], ['code' => 'code', 'state' => $authorization['state']]));
    }

    #[Test]
    public function aRecordOfAnEarlierVersionIsRejected(): void
    {
        $request = $this->createRequest(UserScope::Backend);
        $sessionManager = new SessionManager();
        $sessionManager->setAndSaveSessionData(SessionManager::SESSION_NAME_FLOW, ['state' => 'state', 'pkceCode' => 'verifier'], $request);
        $cookie = $this->cookieOf($sessionManager, $request);

        self::assertNull($this->resolve($cookie, UserScope::Backend, [AuthorizationPurpose::Login], ['code' => 'code', 'state' => 'state']));

        $this->assertOneWarning('OAuth2 backend login failed: no authorization is pending', ['provider' => null]);
    }

    #[Test]
    public function aCallbackWithoutOAuth2CookieWritesNoSession(): void
    {
        $this->start(UserScope::Backend, AuthorizationPurpose::Login);
        $this->start(UserScope::Frontend, AuthorizationPurpose::Login);
        $sessionCount = $this->countSessions();
        self::assertSame(2, $sessionCount);

        self::assertNull($this->resolve(null, UserScope::Backend, [AuthorizationPurpose::Login], ['code' => 'code', 'state' => 'state']));
        self::assertNull($this->resolve(null, UserScope::Frontend, [AuthorizationPurpose::Login], ['code' => 'code', 'state' => 'state']));

        self::assertSame($sessionCount, $this->countSessions());
        self::assertSame(['info', 'info'], array_column($this->logger->records, 'level'));
        self::assertSame('OAuth2 backend login failed: the callback has no OAuth2 session', $this->logger->records[0]['message']);
    }

    #[Test]
    public function anUnreachableIssuerStopsTheLoginWithAnError(): void
    {
        $this->idpReachable = false;

        self::assertNull($this->service()->startAuthorization('oidc', UserScope::Backend, AuthorizationPurpose::Login, $this->createRequest(UserScope::Backend)));

        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertStringStartsWith('OAuth2 provider discovery failed: ', $this->logger->records[0]['message']);
        self::assertSame(['provider' => 'oidc'], $this->logger->records[0]['context']);
    }

    /**
     * @return array{array<string, string>, string}
     */
    private function start(UserScope $scope, AuthorizationPurpose $purpose): array
    {
        $request = $this->createRequest($scope);
        $sessionManager = new SessionManager();
        $url = (string)$this->service(null, $sessionManager)->startAuthorization('oidc', $scope, $purpose, $request);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $authorization);
        $authorization['url'] = $url;

        return [$authorization, $this->cookieOf($sessionManager, $request)];
    }

    /**
     * @param list<AuthorizationPurpose> $purposes
     * @param array<string, string> $parameters
     */
    private function resolve(?string $cookie, UserScope $scope, array $purposes, array $parameters): ?AuthorizationCallback
    {
        return $this->service()->resolveCallback($this->createRequest($scope, $cookie), $scope, $purposes, $parameters);
    }

    private function service(?Oauth2ProviderManager $providerManager = null, ?SessionManager $sessionManager = null): Oauth2Service
    {
        $logManager = self::createStub(LogManager::class);
        $logManager->method('getLogger')->willReturn($this->logger);
        return new Oauth2Service(
            $providerManager ?? $this->get(Oauth2ProviderManager::class),
            $sessionManager ?? new SessionManager(),
            $logManager,
            $this->get(CallbackUriBuilder::class)
        );
    }

    private function cookieOf(SessionManager $sessionManager, ServerRequestInterface $request): string
    {
        $setCookie = $sessionManager->appendOAuth2CookieToResponse(new Response(), $request)->getHeaderLine('Set-Cookie');
        return explode('=', explode(';', $setCookie)[0], 2)[1];
    }

    private function createRequest(UserScope $scope, ?string $cookie = null): ServerRequestInterface
    {
        $serverParams = ['HTTP_HOST' => self::HOST, 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1', 'SCRIPT_NAME' => '/index.php'];
        $request = (new ServerRequest('https://' . self::HOST . '/', 'GET', null, [], $serverParams))
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams($serverParams));
        if ($scope === UserScope::Backend) {
            $request = $request->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
            $cookieName = 'be_typo_user_oauth2';
        } else {
            $site = new Site('main', 1, [
                'base' => 'https://' . self::HOST . '/',
                'enabled_oauth2_providers' => 'oidc',
                'languages' => [
                    ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
                    ['languageId' => 1, 'title' => 'German', 'locale' => 'de_DE.UTF-8', 'base' => '/de/'],
                ],
            ]);
            $request = $request->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
                ->withAttribute('site', $site)
                ->withAttribute('language', $site->getLanguageById(1));
            $cookieName = 'fe_typo_user_oauth2';
        }
        if ($cookie !== null) {
            $request = $request->withCookieParams([$cookieName => $cookie]);
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $request;
    }

    private function lastRequest(string $path): RequestInterface
    {
        $request = end($this->requests);
        self::assertInstanceOf(RequestInterface::class, $request);
        self::assertSame($path, $request->getUri()->getPath());
        return $request;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function assertOneWarning(string $message, array $context): void
    {
        self::assertCount(1, $this->logger->records, json_encode($this->logger->records, JSON_THROW_ON_ERROR));
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame($message, $this->logger->records[0]['message']);
        self::assertSame($context, $this->logger->records[0]['context']);
    }

    private function countSessions(): int
    {
        $connectionPool = $this->get(ConnectionPool::class);
        return $connectionPool->getConnectionForTable('be_sessions')->count('*', 'be_sessions', [])
            + $connectionPool->getConnectionForTable('fe_sessions')->count('*', 'fe_sessions', []);
    }
}
