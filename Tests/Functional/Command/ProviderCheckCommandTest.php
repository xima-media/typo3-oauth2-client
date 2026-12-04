<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional\Command;

use GuzzleHttp\Promise\Create;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Http\Response;
use Waldhacker\Oauth2Client\Command\ProviderCheckCommand;
use Waldhacker\Oauth2Client\Tests\Functional\AbstractFunctionalTestCase;

final class ProviderCheckCommandTest extends AbstractFunctionalTestCase
{
    private const ISSUER = 'https://idp.example.org/application/o/typo3/';

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'oauth2_client' => [
                'providers' => [
                    'oidc' => [
                        'label' => 'OIDC',
                        'issuer' => self::ISSUER,
                        'options' => ['clientId' => 'client', 'clientSecret' => 'secret'],
                    ],
                    'manual' => [
                        'label' => 'Manual',
                        'scopes' => ['frontend'],
                        'options' => [
                            'clientId' => 'client',
                            'urlAuthorize' => 'https://login.example.org/authorize',
                            'urlAccessToken' => 'https://login.example.org/token',
                            'urlResourceOwnerDetails' => 'https://login.example.org/userinfo',
                        ],
                    ],
                ],
            ],
        ],
    ];

    private string $discoveredIssuer = self::ISSUER;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['oauth2_client_test'] = fn(callable $handler): \Closure => function (RequestInterface $request) {
            $response = new Response();
            $response->getBody()->write(json_encode([
                'issuer' => $this->discoveredIssuer,
                'authorization_endpoint' => 'https://idp.example.org/application/o/authorize/',
                'token_endpoint' => 'https://idp.example.org/application/o/token/',
                'userinfo_endpoint' => 'https://idp.example.org/application/o/userinfo/',
            ], JSON_THROW_ON_ERROR));
            return Create::promiseFor($response);
        };

        $siteWriter = $this->get(SiteWriter::class);
        $siteWriter->write('main', [
            'rootPageId' => 1,
            'base' => 'https://www.example.org/',
            'enabled_oauth2_providers' => 'oidc',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
                ['languageId' => 1, 'title' => 'German', 'locale' => 'de_DE.UTF-8', 'base' => '/de/', 'oauth2_callback_slug' => 'sso'],
                ['languageId' => 2, 'title' => 'Danish', 'locale' => 'da_DK.UTF-8', 'base' => '/da/', 'enabled_oauth2_providers' => 'manual'],
            ],
        ]);
        $siteWriter->write('other', [
            'rootPageId' => 2,
            'base' => 'https://other.example.org/',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => '/'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['oauth2_client_test']);
        parent::tearDown();
    }

    #[Test]
    public function printsTheDiscoveredEndpointsAndEveryRedirectUri(): void
    {
        $tester = new CommandTester($this->get(ProviderCheckCommand::class));

        $result = $tester->execute(['provider' => 'oidc', '--base-url' => 'https://cms.example.org']);
        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $result);
        self::assertStringContainsString(self::ISSUER . '.well-known/openid-configuration (OK)', $output);
        self::assertStringContainsString('https://idp.example.org/application/o/token/', $output);
        self::assertStringContainsString('S256', $output);
        self::assertStringContainsString('https://cms.example.org/typo3/login?loginProvider=1616569531&oauth2-provider=oidc&login_status=login&commandLI=attempt', $output);
        self::assertStringContainsString('https://cms.example.org/typo3/oauth2/callback/handle?oauth2-provider=oidc&action=callback', $output);
        self::assertStringContainsString('https://www.example.org/_oauth2?oauth2-provider=oidc&logintype=login', $output);
        self::assertStringContainsString('https://www.example.org/_oauth2?oauth2-provider=oidc&tx_oauth2client%5Baction%5D=verify', $output);
        self::assertStringContainsString('https://www.example.org/de/sso?oauth2-provider=oidc&logintype=login', $output);
        self::assertStringNotContainsString('/da/', $output);
        self::assertStringNotContainsString('other.example.org', $output);
    }

    #[Test]
    public function backendRedirectUrisFollowTheBackendEntryPoint(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['entryPoint'] = '/admin';
        $tester = new CommandTester($this->get(ProviderCheckCommand::class));

        $tester->execute(['provider' => 'oidc', '--base-url' => 'https://cms.example.org/sub/']);

        self::assertStringContainsString('https://cms.example.org/sub/admin/login?loginProvider=1616569531&oauth2-provider=oidc', $tester->getDisplay());
        self::assertStringContainsString('https://cms.example.org/sub/admin/oauth2/callback/handle?oauth2-provider=oidc', $tester->getDisplay());
    }

    #[Test]
    public function backendRedirectUrisWithoutBaseUrlArePaths(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['entryPoint'] = '/admin';
        $tester = new CommandTester($this->get(ProviderCheckCommand::class));

        $tester->execute(['provider' => 'oidc']);

        self::assertStringContainsString(' /admin/login?loginProvider=1616569531&oauth2-provider=oidc', $tester->getDisplay());
        self::assertStringContainsString('--base-url', $tester->getDisplay());
    }

    #[Test]
    public function aFrontendOnlyProviderHasNoBackendRedirectUris(): void
    {
        $tester = new CommandTester($this->get(ProviderCheckCommand::class));

        $result = $tester->execute(['provider' => 'manual']);
        $output = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $result);
        self::assertStringContainsString('https://login.example.org/authorize', $output);
        self::assertStringContainsString('https://www.example.org/da/_oauth2?oauth2-provider=manual&logintype=login', $output);
        self::assertStringNotContainsString('/typo3/', $output);
        self::assertStringNotContainsString('Discovery', $output);
    }

    #[Test]
    public function anIssuerMismatchFails(): void
    {
        $this->discoveredIssuer = 'https://evil.example.org/';
        $tester = new CommandTester($this->get(ProviderCheckCommand::class));

        $result = $tester->execute([]);

        self::assertSame(Command::FAILURE, $result);
        self::assertStringContainsString('(FAILED)', $tester->getDisplay());
        self::assertStringContainsString('https://evil.example.org/', $tester->getDisplay());
    }

    #[Test]
    public function anUnknownProviderFails(): void
    {
        $tester = new CommandTester($this->get(ProviderCheckCommand::class));

        self::assertSame(Command::FAILURE, $tester->execute(['provider' => 'unknown']));
    }
}
