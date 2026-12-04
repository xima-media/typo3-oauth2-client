<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional\Authentication;

use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;
use Waldhacker\Oauth2Client\Authentication\BackendAuthenticationService;
use Waldhacker\Oauth2Client\Authentication\FrontendAuthenticationService;
use Waldhacker\Oauth2Client\Authorization\AuthorizationCallback;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Authorization\PendingAuthorization;
use Waldhacker\Oauth2Client\Backend\LoginProvider\Oauth2LoginProvider;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\CallbackUriBuilder;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Service\SiteService;
use Waldhacker\Oauth2Client\Session\SessionManager;
use Waldhacker\Oauth2Client\Tests\Functional\AbstractFunctionalTestCase;
use Waldhacker\Oauth2Client\Tests\Functional\InMemoryLogger;

/**
 * Every failed login leaves exactly one warning with provider and remote id, never tokens or claims.
 */
final class LoginFailureLoggingTest extends AbstractFunctionalTestCase
{
    private InMemoryLogger $logger;
    private InMemoryLogger $identityLogger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Identity/Fixtures/BackendUsers.csv');
        $this->importCSVDataSet(__DIR__ . '/../Identity/Fixtures/FrontendUsers.csv');
        $this->logger = new InMemoryLogger();
        $this->identityLogger = new InMemoryLogger();
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    /**
     * Callback failures before the token request are logged by Oauth2Service::resolveCallback(), see Oauth2ServiceTest.
     */
    public static function failedLoginDataProvider(): \Generator
    {
        yield 'access token request failed' => ['token', 'linked', 'the access token request failed', null];
        yield 'resource owner request failed' => ['owner', 'linked', 'the resource owner request failed', null];
        yield 'unknown identity' => ['', 'unknown', 'is linked to the remote user', 'unknown'];
        yield 'disabled user' => ['', 'disabled', 'is linked to the remote user', 'disabled'];
    }

    public static function failedFrontendLoginDataProvider(): \Generator
    {
        yield 'provider not configured' => ['unconfigured', 'linked', 'the provider is not configured for the', null];
        yield 'callback without code' => ['no-code', 'linked', 'the callback has no code or state', null];
        yield 'state mismatch' => ['state', 'linked', 'the state does not match the session', null];
        yield from self::failedLoginDataProvider();
    }

    #[Test]
    #[DataProvider('failedLoginDataProvider')]
    public function failedBackendLoginLogsOneWarning(string $failure, string $remoteId, string $reason, ?string $loggedRemoteId): void
    {
        self::assertNull($this->backendService($failure, $remoteId)->getUser());

        $this->assertOneWarning('OAuth2 backend login failed: ', $reason, $loggedRemoteId);
        self::assertSame([], $this->identityLogger->records);
    }

    #[Test]
    #[DataProvider('failedFrontendLoginDataProvider')]
    public function failedFrontendLoginLogsOneWarning(string $failure, string $remoteId, string $reason, ?string $loggedRemoteId): void
    {
        self::assertNull($this->frontendService($failure, $remoteId)->getUser());

        $this->assertOneWarning('OAuth2 frontend login failed: ', $reason, $loggedRemoteId);
        self::assertSame([], $this->identityLogger->records);
    }

    #[Test]
    public function ambiguousIdentityLogsTheMatchingUsers(): void
    {
        self::assertNull($this->backendService('', 'twice')->getUser());
        self::assertNull($this->frontendService('', 'twice')->getUser());

        self::assertCount(2, $this->logger->records);
        self::assertCount(2, $this->identityLogger->records);
        self::assertSame([11, 12], $this->identityLogger->records[0]['context']['userUids']);
        self::assertSame([3, 4], $this->identityLogger->records[1]['context']['userUids']);
    }

    #[Test]
    public function successfulLoginLogsNothing(): void
    {
        self::assertSame(10, (int)($this->backendService('', 'linked')->getUser()['uid'] ?? 0));
        self::assertSame(1, (int)($this->frontendService('', 'linked')->getUser()['uid'] ?? 0));

        self::assertSame([], $this->logger->records);
        self::assertSame([], $this->identityLogger->records);
    }

    private function assertOneWarning(string $prefix, string $reason, ?string $remoteId): void
    {
        self::assertCount(1, $this->logger->records);
        $record = $this->logger->records[0];
        self::assertSame('warning', $record['level']);
        self::assertStringStartsWith($prefix, $record['message']);
        self::assertStringContainsString($reason, $record['message']);
        self::assertSame(['provider' => 'mock', 'remoteId' => $remoteId], $record['context']);
        self::assertStringNotContainsString('secret-token', json_encode($record, JSON_THROW_ON_ERROR));
    }

    private function backendService(string $failure, string $remoteId): BackendAuthenticationService
    {
        $authorization = new PendingAuthorization('mock', UserScope::Backend, AuthorizationPurpose::Login, 'https://example.org/typo3/login', 'state');
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('https://example.org/typo3/login'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE, new AuthorizationCallback($authorization, 'code'))
            ->withQueryParams(['loginProvider' => Oauth2LoginProvider::PROVIDER_ID, 'code' => 'code', 'state' => 'state']);

        $subject = new BackendAuthenticationService(
            $this->providerManager($failure),
            $this->oauth2Service($failure, $remoteId),
            self::createStub(SessionManager::class),
            new IdentityService($this->get(ConnectionPool::class), $this->identityLogger),
            $this->get(ResponseFactoryInterface::class),
            $this->eventDispatcher()
        );
        $subject->setLogger($this->logger);
        $subject->initAuth('getUserBE', ['status' => 'login'], ['db_user' => []], new \stdClass());

        return $subject;
    }

    private function frontendService(string $failure, string $remoteId): FrontendAuthenticationService
    {
        $request = (new ServerRequest('https://example.org/_oauth2'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
            ->withAttribute(RequestStates::CONTROLLER_ATTRIBUTE, RequestStates::CONTROLLER_LOGIN)
            ->withAttribute(RequestStates::ACTION_ATTRIBUTE, RequestStates::ACTION_LOGIN_VERIFY)
            ->withAttribute('oauth2.requestedProvider', 'mock')
            ->withAttribute('oauth2.code', $failure === 'no-code' ? '' : 'code')
            ->withAttribute('oauth2.state', 'state');
        $GLOBALS['TYPO3_REQUEST'] = $request;

        $site = new Site('main', 1, [
            'base' => 'https://example.org/',
            'oauth2_storage_pid' => 2,
            'languages' => [['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/']],
        ]);
        $siteService = self::createStub(SiteService::class);
        $siteService->method('getSite')->willReturn($site);
        $siteService->method('getLanguage')->willReturn($site->getDefaultLanguage());

        $subject = new FrontendAuthenticationService(
            $this->providerManager($failure),
            $this->oauth2Service($failure, $remoteId),
            self::createStub(SessionManager::class),
            new IdentityService($this->get(ConnectionPool::class), $this->identityLogger),
            $siteService,
            self::createStub(CallbackUriBuilder::class),
            new RequestStates(),
            $this->get(ResponseFactoryInterface::class),
            $this->eventDispatcher()
        );
        $subject->setLogger($this->logger);

        return $subject;
    }

    private function providerManager(string $failure): Oauth2ProviderManager
    {
        $providerManager = self::createStub(Oauth2ProviderManager::class);
        $providerManager->method('hasBackendProvider')->willReturn($failure !== 'unconfigured');
        $providerManager->method('hasFrontendProvider')->willReturn($failure !== 'unconfigured');
        return $providerManager;
    }

    private function oauth2Service(string $failure, string $remoteId): Oauth2Service
    {
        $oauth2Service = self::createStub(Oauth2Service::class);
        $oauth2Service->method('buildGetResourceOwnerProvider')
            ->willReturn($failure === 'state' ? null : self::createStub(AbstractProvider::class));
        $oauth2Service->method('buildProviderForCallback')->willReturn(self::createStub(AbstractProvider::class));
        $oauth2Service->method('buildGetResourceOwnerAccessToken')
            ->willReturn($failure === 'token' ? null : new AccessToken(['access_token' => 'secret-token']));
        $oauth2Service->method('getResourceOwner')
            ->willReturn($failure === 'owner' ? null : new GenericResourceOwner(['sub' => $remoteId], 'sub'));
        return $oauth2Service;
    }

    private function eventDispatcher(): EventDispatcherInterface
    {
        return new class () implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
    }
}
