<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Unit\Events\Listener;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\AbstractUserAuthentication;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Authentication\Event\BeforeRequestTokenProcessedEvent;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Security\RequestToken;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Waldhacker\Oauth2Client\Authorization\AuthorizationCallback;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Authorization\PendingAuthorization;
use Waldhacker\Oauth2Client\Backend\LoginProvider\Oauth2LoginProvider;
use Waldhacker\Oauth2Client\Events\Listener\GenerateRequestTokenListener;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\OidcDiscovery;
use Waldhacker\Oauth2Client\Service\SiteService;

final class GenerateRequestTokenListenerTest extends UnitTestCase
{
    #[Test]
    public function aMatchingFrontendLoginCallbackGetsAFrontendToken(): void
    {
        $request = $this->createFrontendRequest(['code' => 'code', 'state' => 'state'])
            ->withAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE, $this->createCallback(UserScope::Frontend, AuthorizationPurpose::Login));

        $token = $this->dispatch($this->createFrontendUser(), $request);

        self::assertInstanceOf(RequestToken::class, $token);
        self::assertSame('core/user-auth/fe', $token->scope);
    }

    #[Test]
    public function aMatchingBackendLoginCallbackGetsABackendToken(): void
    {
        $request = (new ServerRequest('https://www.example.org/typo3/login'))
            ->withQueryParams(['loginProvider' => Oauth2LoginProvider::PROVIDER_ID, 'code' => 'code', 'state' => 'state'])
            ->withAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE, $this->createCallback(UserScope::Backend, AuthorizationPurpose::Login));

        $token = $this->dispatch($this->createBackendUser(), $request);

        self::assertInstanceOf(RequestToken::class, $token);
        self::assertSame('core/user-auth/be', $token->scope);
    }

    #[Test]
    public function aFrontendAuthorizationStartWithoutCredentialsGetsAToken(): void
    {
        $token = $this->dispatch($this->createFrontendUser(), $this->createAuthorizationStart('mock', ['user' => '', 'pass' => '']));

        self::assertInstanceOf(RequestToken::class, $token);
        self::assertSame('core/user-auth/fe', $token->scope);
    }

    #[Test]
    public function aValidTokenOfTheRequestIsKept(): void
    {
        $requestToken = RequestToken::create('core/user-auth/fe')->withParams(['pid' => '2']);

        $token = $this->dispatch($this->createFrontendUser(), $this->createAuthorizationStart('mock', []), $requestToken);

        self::assertSame($requestToken, $token);
    }

    /**
     * @return iterable<string, array{0: bool, 1: ServerRequestInterface}>
     */
    public static function requestsWithoutTokenProvider(): iterable
    {
        yield 'frontend password login' => [
            true,
            self::createFrontendRequest()->withParsedBody(['logintype' => 'login', 'user' => 'user', 'pass' => 'pass']),
        ];
        yield 'frontend authorization start with a username' => [true, self::createAuthorizationStart('mock', ['user' => 'user'])];
        yield 'frontend authorization start with a password' => [true, self::createAuthorizationStart('mock', ['pass' => 'pass'])];
        yield 'frontend authorization start with the username 0' => [true, self::createAuthorizationStart('mock', ['user' => '0', 'pass' => '0'])];
        yield 'frontend authorization start with an unknown provider' => [true, self::createAuthorizationStart('unknown', [])];
        yield 'frontend authorization start with a provider not enabled for the site' => [true, self::createAuthorizationStart('disabled', [])];
        yield 'frontend authorization start with a backend provider' => [true, self::createAuthorizationStart('backend', [])];
        yield 'frontend callback without a matching authorization' => [
            true,
            (new RequestStates())->setCurrentAction(
                RequestStates::ACTION_CALLBACK_FAILED,
                self::createFrontendRequest(['code' => 'code', 'state' => 'state'])
            ),
        ];
        yield 'frontend linking callback' => [
            true,
            self::createFrontendRequest(['code' => 'code', 'state' => 'state'])
                ->withAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE, self::createCallback(UserScope::Frontend, AuthorizationPurpose::Link)),
        ];
        yield 'backend password login' => [
            false,
            (new ServerRequest('https://www.example.org/typo3/login', 'POST'))
                ->withParsedBody(['login_status' => 'login', 'username' => 'admin', 'userident' => 'password']),
        ];
        yield 'backend authorization start' => [
            false,
            (new ServerRequest('https://www.example.org/typo3/login', 'POST'))
                ->withQueryParams(['loginProvider' => Oauth2LoginProvider::PROVIDER_ID])
                ->withParsedBody(['login_status' => 'login', 'oauth2-provider' => 'mock']),
        ];
        yield 'backend callback without a matching authorization' => [
            false,
            (new ServerRequest('https://www.example.org/typo3/login'))
                ->withQueryParams(['loginProvider' => Oauth2LoginProvider::PROVIDER_ID, 'code' => 'code', 'state' => 'state']),
        ];
    }

    #[Test]
    #[DataProvider('requestsWithoutTokenProvider')]
    public function otherLoginsKeepTheCoreCheck(bool $frontend, ServerRequestInterface $request): void
    {
        $user = $frontend ? $this->createFrontendUser() : $this->createBackendUser();

        self::assertNull($this->dispatch($user, $request));
    }

    private function dispatch(AbstractUserAuthentication $user, ServerRequestInterface $request, ?RequestToken $requestToken = null): RequestToken|false|null
    {
        $extensionConfiguration = self::createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([
            'providers' => [
                'mock' => ['label' => 'Mock'],
                'disabled' => ['label' => 'Disabled'],
                'backend' => ['label' => 'Backend', 'scopes' => [Oauth2ProviderManager::SCOPE_BACKEND]],
            ],
        ]);
        $providerManager = new Oauth2ProviderManager(
            $extensionConfiguration,
            new SiteService(),
            self::createStub(OidcDiscovery::class),
            self::createStub(GuzzleClientFactory::class)
        );
        $event = new BeforeRequestTokenProcessedEvent($user, $request, $requestToken);

        (new GenerateRequestTokenListener($providerManager, new RequestStates()))($event);

        return $event->getRequestToken();
    }

    private function createFrontendUser(): FrontendUserAuthentication
    {
        $user = self::createStub(FrontendUserAuthentication::class);
        $user->loginType = 'FE';
        return $user;
    }

    private function createBackendUser(): BackendUserAuthentication
    {
        $user = self::createStub(BackendUserAuthentication::class);
        $user->loginType = 'BE';
        return $user;
    }

    /**
     * @param array<string, string> $parsedBody
     */
    private static function createAuthorizationStart(string $providerId, array $parsedBody): ServerRequestInterface
    {
        $request = self::createFrontendRequest()
            ->withParsedBody(['logintype' => 'login', 'oauth2-provider' => $providerId] + $parsedBody)
            ->withAttribute('oauth2.requestedProvider', $providerId);
        return (new RequestStates())->setCurrentAction(RequestStates::ACTION_LOGIN_AUTHORIZE, $request);
    }

    /**
     * @param array<string, string> $queryParameters
     */
    private static function createFrontendRequest(array $queryParameters = []): ServerRequestInterface
    {
        $site = new Site('main', 1, [
            'base' => 'https://www.example.org/',
            'enabled_oauth2_providers' => 'mock,backend',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
            ],
        ]);

        return (new ServerRequest('https://www.example.org/login', 'POST'))
            ->withQueryParams($queryParameters)
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getLanguageById(0));
    }

    private static function createCallback(UserScope $scope, AuthorizationPurpose $purpose): AuthorizationCallback
    {
        return new AuthorizationCallback(
            new PendingAuthorization('mock', $scope, $purpose, 'https://www.example.org/login', 'state'),
            'code'
        );
    }
}
