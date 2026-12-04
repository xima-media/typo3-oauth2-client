<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Waldhacker\Oauth2Client\Service\SiteService;

final class SiteServiceTest extends UnitTestCase
{
    public static function callbackUriDataProvider(): \Generator
    {
        yield 'default language, default slug' => [[], [], 0, 'https://example.org/_oauth2'];
        yield 'language base, default slug' => [[], [], 1, 'https://example.org/de/_oauth2'];
        yield 'absolute language base' => [[], ['base' => 'https://example.ch/'], 1, 'https://example.ch/_oauth2'];
        yield 'slug of the site' => [['oauth2_callback_slug' => 'login'], [], 1, 'https://example.org/de/login'];
        yield 'slug of the language' => [['oauth2_callback_slug' => 'login'], ['oauth2_callback_slug' => 'anmelden'], 1, 'https://example.org/de/anmelden'];
        yield 'slug with slashes' => [['oauth2_callback_slug' => '/auth/callback/'], [], 0, 'https://example.org/auth/callback'];
    }

    /**
     * @param array<string, string> $siteConfiguration
     * @param array<string, string> $germanConfiguration
     */
    #[Test]
    #[DataProvider('callbackUriDataProvider')]
    public function theCallbackUriHasNoQuery(array $siteConfiguration, array $germanConfiguration, int $languageId, string $expected): void
    {
        $site = new Site('main', 1, array_replace([
            'base' => 'https://example.org/',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
                array_replace(['languageId' => 1, 'title' => 'German', 'locale' => 'de_DE.UTF-8', 'base' => '/de/'], $germanConfiguration),
            ],
        ], $siteConfiguration));
        $request = (new ServerRequest('https://example.org/'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getLanguageById($languageId));

        $callbackUri = (new SiteService())->buildCallbackUri($request);

        self::assertSame($expected, $callbackUri);
        self::assertStringNotContainsString('?', $callbackUri);
    }

    #[Test]
    public function aRequestWithoutSiteUsesItsHostAndTheDefaultSlug(): void
    {
        self::assertSame('https://example.org/_oauth2', (new SiteService())->buildCallbackUri(new ServerRequest('https://example.org/any/page?id=1')));
    }
}
