<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional\Service;

use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Log\LogManager;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Session\SessionManager;
use Waldhacker\Oauth2Client\Tests\Functional\AbstractFunctionalTestCase;
use Waldhacker\Oauth2Client\Tests\Functional\InMemoryLogger;

/**
 * Authorization and callback of a provider configured by its issuer, with every
 * HTTP request answered by a handler in the TYPO3 HTTP configuration.
 */
final class Oauth2ServiceTest extends AbstractFunctionalTestCase
{
    private const ISSUER = 'https://idp.example.org/application/o/typo3/';
    private const CALLBACK = 'https://typo3.example.org/typo3/login';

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

    protected function setUp(): void
    {
        parent::setUp();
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
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['oauth2_client_test']);
        parent::tearDown();
    }

    #[Test]
    public function theCodeVerifierOfTheAuthorizationIsSentWithTheTokenRequest(): void
    {
        $subject = $this->get(Oauth2Service::class);
        $request = $this->createBackendRequest();

        $authorizationUrl = (string)$subject->buildGetResourceOwnerAuthorizationUrl('oidc', self::CALLBACK, $request);
        parse_str((string)parse_url($authorizationUrl, PHP_URL_QUERY), $authorization);
        self::assertStringStartsWith('https://idp.example.org/application/o/authorize/?', $authorizationUrl);
        self::assertSame('S256', $authorization['code_challenge_method'] ?? null);

        $provider = $subject->buildGetResourceOwnerProvider((string)$authorization['state'], 'oidc', self::CALLBACK, $request);
        self::assertNotNull($provider);
        self::assertNotNull($subject->buildGetResourceOwnerAccessToken($provider, 'code'));

        $tokenRequest = end($this->requests);
        self::assertInstanceOf(RequestInterface::class, $tokenRequest);
        self::assertSame('/application/o/token/', $tokenRequest->getUri()->getPath());
        parse_str((string)$tokenRequest->getBody(), $tokenParameters);
        $codeVerifier = (string)($tokenParameters['code_verifier'] ?? '');
        self::assertSame(
            $authorization['code_challenge'],
            rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=')
        );
    }

    #[Test]
    public function theStateAndTheCodeVerifierAreUsedOnce(): void
    {
        $subject = $this->get(Oauth2Service::class);
        $request = $this->createBackendRequest();
        $authorizationUrl = (string)$subject->buildGetResourceOwnerAuthorizationUrl('oidc', self::CALLBACK, $request);
        parse_str((string)parse_url($authorizationUrl, PHP_URL_QUERY), $authorization);

        self::assertNotNull($subject->buildGetResourceOwnerProvider((string)$authorization['state'], 'oidc', self::CALLBACK, $request));
        self::assertNull($subject->buildGetResourceOwnerProvider((string)$authorization['state'], 'oidc', self::CALLBACK, $request));
        self::assertNull($this->get(SessionManager::class)->getSessionData(SessionManager::SESSION_NAME_PKCE_CODE, $request));
    }

    #[Test]
    public function anUnreachableIssuerStopsTheLoginWithAnError(): void
    {
        $this->idpReachable = false;
        $logger = new InMemoryLogger();
        $logManager = self::createStub(LogManager::class);
        $logManager->method('getLogger')->willReturn($logger);
        $subject = new Oauth2Service($this->get(Oauth2ProviderManager::class), $this->get(SessionManager::class), $logManager);

        self::assertNull($subject->buildGetResourceOwnerAuthorizationUrl('oidc', self::CALLBACK, $this->createBackendRequest()));

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertStringStartsWith('OAuth2 provider discovery failed: ', $logger->records[0]['message']);
        self::assertSame(['provider' => 'oidc'], $logger->records[0]['context']);
    }

    private function createBackendRequest(): ServerRequest
    {
        $serverParams = ['HTTP_HOST' => 'typo3.example.org', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'];
        return (new ServerRequest(self::CALLBACK, 'GET', null, [], $serverParams))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', NormalizedParams::createFromServerParams($serverParams));
    }
}
