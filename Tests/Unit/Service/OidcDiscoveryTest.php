<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Unit\Service;

use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Http\Request;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Waldhacker\Oauth2Client\Exception\DiscoveryException;
use Waldhacker\Oauth2Client\Service\OidcDiscovery;

final class OidcDiscoveryTest extends UnitTestCase
{
    private const ISSUER = 'https://idp.example.org/application/o/typo3/';

    /**
     * @var array<string, mixed>
     */
    private array $cacheEntries = [];

    /**
     * @var list<string>
     */
    private array $requestedUrls = [];

    #[Test]
    public function discoveryUrlIsBelowTheIssuer(): void
    {
        self::assertSame('https://idp.example.org/application/o/typo3/.well-known/openid-configuration', OidcDiscovery::buildDiscoveryUrl(self::ISSUER));
        self::assertSame('https://idp.example.org/realms/a/.well-known/openid-configuration', OidcDiscovery::buildDiscoveryUrl('https://idp.example.org/realms/a'));
    }

    #[Test]
    public function providerOptionsComeFromTheDiscoveryDocument(): void
    {
        $subject = $this->createSubject(json_encode(self::document(), JSON_THROW_ON_ERROR));

        self::assertSame([
            'urlAuthorize' => 'https://idp.example.org/authorize',
            'urlAccessToken' => 'https://idp.example.org/token',
            'responseResourceOwnerId' => 'sub',
            'scopes' => ['openid', 'email', 'profile'],
            'scopeSeparator' => ' ',
            'pkceMethod' => 'S256',
            'urlResourceOwnerDetails' => 'https://idp.example.org/userinfo',
            'clientId' => 'client',
        ], OidcDiscovery::buildProviderOptions($subject->getConfiguration(self::ISSUER), ['clientId' => 'client']));
        self::assertSame([OidcDiscovery::buildDiscoveryUrl(self::ISSUER)], $this->requestedUrls);
    }

    #[Test]
    public function aMissingUserInfoEndpointMustBeConfigured(): void
    {
        $document = self::document();
        unset($document['userinfo_endpoint']);
        $configuration = $this->createSubject(json_encode($document, JSON_THROW_ON_ERROR))->getConfiguration(self::ISSUER);

        $options = OidcDiscovery::buildProviderOptions($configuration, ['urlResourceOwnerDetails' => 'https://idp.example.org/me']);
        self::assertSame('https://idp.example.org/me', $options['urlResourceOwnerDetails']);

        $this->expectException(DiscoveryException::class);
        $this->expectExceptionCode(1796400005);
        OidcDiscovery::buildProviderOptions($configuration, []);
    }

    #[Test]
    public function aTrailingSlashDifferenceInTheIssuerIsTolerated(): void
    {
        $subject = $this->createSubject(json_encode(self::document(), JSON_THROW_ON_ERROR));

        self::assertSame(self::ISSUER, $subject->fetchConfiguration(rtrim(self::ISSUER, '/'))['issuer']);
    }

    #[Test]
    public function theDocumentIsCachedPerIssuer(): void
    {
        $subject = $this->createSubject(json_encode(self::document(), JSON_THROW_ON_ERROR));

        $subject->getConfiguration(self::ISSUER);
        $subject->getConfiguration(self::ISSUER);

        self::assertCount(1, $this->requestedUrls);
        self::assertCount(1, $this->cacheEntries);
    }

    public static function invalidDocumentDataProvider(): \Generator
    {
        $otherIssuer = self::document();
        $otherIssuer['issuer'] = 'https://evil.example.org/';
        yield 'other issuer' => [json_encode($otherIssuer, JSON_THROW_ON_ERROR), 1796400003];

        $noIssuer = self::document();
        unset($noIssuer['issuer']);
        yield 'no issuer' => [json_encode($noIssuer, JSON_THROW_ON_ERROR), 1796400003];

        $noTokenEndpoint = self::document();
        unset($noTokenEndpoint['token_endpoint']);
        yield 'no token endpoint' => [json_encode($noTokenEndpoint, JSON_THROW_ON_ERROR), 1796400004];

        $relativeEndpoint = self::document();
        $relativeEndpoint['authorization_endpoint'] = '/authorize';
        yield 'relative endpoint' => [json_encode($relativeEndpoint, JSON_THROW_ON_ERROR), 1796400004];

        $otherScheme = self::document();
        $otherScheme['token_endpoint'] = 'javascript:alert(1)';
        yield 'endpoint without http scheme' => [json_encode($otherScheme, JSON_THROW_ON_ERROR), 1796400004];

        $invalidUserInfo = self::document();
        $invalidUserInfo['userinfo_endpoint'] = ['https://idp.example.org/userinfo'];
        yield 'invalid user info endpoint' => [json_encode($invalidUserInfo, JSON_THROW_ON_ERROR), 1796400004];

        yield 'not JSON' => ['<html></html>', 1796400002];
        yield 'JSON but no object' => ['"issuer"', 1796400002];
        yield 'unreachable' => [null, 1796400001];
    }

    #[Test]
    #[DataProvider('invalidDocumentDataProvider')]
    public function anUnusableDocumentThrowsAndIsNotCached(?string $body, int $expectedCode): void
    {
        $subject = $this->createSubject($body);

        try {
            $subject->getConfiguration(self::ISSUER);
            self::fail('No exception thrown');
        } catch (DiscoveryException $exception) {
            self::assertSame($expectedCode, $exception->getCode());
        }
        self::assertSame([], $this->cacheEntries);
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        return [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => 'https://idp.example.org/authorize',
            'token_endpoint' => 'https://idp.example.org/token',
            'userinfo_endpoint' => 'https://idp.example.org/userinfo',
            'jwks_uri' => 'https://idp.example.org/jwks',
        ];
    }

    /**
     * @param string|null $body null: the request fails
     */
    private function createSubject(?string $body): OidcDiscovery
    {
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturnCallback(function (string $url) use ($body): Response {
            $this->requestedUrls[] = $url;
            if ($body === null) {
                throw new ConnectException('Connection refused', new Request($url, 'GET'));
            }
            $response = new Response();
            $response->getBody()->write($body);
            return $response;
        });

        $cache = self::createStub(FrontendInterface::class);
        $cache->method('get')->willReturnCallback(fn(string $identifier): mixed => $this->cacheEntries[$identifier] ?? false);
        $cache->method('set')->willReturnCallback(function (string $identifier, mixed $data): void {
            $this->cacheEntries[$identifier] = $data;
        });

        return new OidcDiscovery($requestFactory, $cache);
    }
}
