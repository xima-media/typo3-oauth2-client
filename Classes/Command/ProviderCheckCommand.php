<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Site\SiteFinder;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Domain\Model\ProviderConfiguration;
use Waldhacker\Oauth2Client\Exception\DiscoveryException;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\CallbackUriBuilder;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Service\OidcDiscovery;

#[AsCommand(
    name: 'oauth2:provider:check',
    description: 'Check the configuration of OAuth2 providers and print the redirect URIs to register at the provider. Read-only.',
)]
class ProviderCheckCommand extends Command
{
    public function __construct(
        private readonly Oauth2ProviderManager $oauth2ProviderManager,
        private readonly OidcDiscovery $oidcDiscovery,
        private readonly CallbackUriBuilder $callbackUriBuilder,
        private readonly SiteFinder $siteFinder,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('provider', InputArgument::OPTIONAL, 'Provider identifier; all providers if omitted')
            ->addOption(
                'base-url',
                null,
                InputOption::VALUE_REQUIRED,
                'Scheme and host of the backend, e.g. https://www.example.com (the CLI does not know them)'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $providers = $this->oauth2ProviderManager->getConfiguredProviders() ?? [];
        $providerId = $input->getArgument('provider');
        if (is_string($providerId)) {
            if (!isset($providers[$providerId])) {
                $io->error(sprintf('The provider "%s" is not configured.', $providerId));
                return Command::FAILURE;
            }
            $providers = [$providerId => $providers[$providerId]];
        }
        if ($providers === []) {
            $io->warning('No OAuth2 providers are configured.');
            return Command::SUCCESS;
        }
        $baseUrl = $input->getOption('base-url');
        $baseUrl = is_string($baseUrl) ? $baseUrl : null;

        $result = Command::SUCCESS;
        $redirectUris = [];
        $hasBackendRedirectUris = false;
        foreach ($providers as $provider) {
            if (!$this->checkProvider($provider, $io)) {
                $result = Command::FAILURE;
            }
            foreach ($this->buildRedirectUris($provider, $baseUrl) as [$usedFor, $redirectUri]) {
                // Two site languages may share a title, never a redirect URI
                $redirectUris[$redirectUri] ??= [$usedFor, $redirectUri, []];
                $redirectUris[$redirectUri][2][] = $provider->getIdentifier();
            }
            $hasBackendRedirectUris = $hasBackendRedirectUris || $provider->hasScope(Oauth2ProviderManager::SCOPE_BACKEND);
        }

        $io->section('Redirect URIs');
        if ($redirectUris === []) {
            $io->text('No redirect URIs: no provider is enabled for the backend or any site.');
        } else {
            $io->table(['Used for', 'Redirect URI', 'Providers'], array_map(
                static fn(array $row): array => [$row[0], $row[1], implode(', ', $row[2])],
                array_values($redirectUris)
            ));
        }
        if ($baseUrl === null && $hasBackendRedirectUris) {
            $io->note('Backend redirect URIs are relative: add --base-url=https://<backend host> for absolute ones.');
        }
        return $result;
    }

    private function checkProvider(ProviderConfiguration $provider, SymfonyStyle $io): bool
    {
        $io->section(sprintf('%s (%s)', $provider->getIdentifier(), $provider->getLabel()));
        $options = $provider->getOptions();
        $valid = true;

        if ($provider->getIssuer() !== '') {
            $discoveryUrl = OidcDiscovery::buildDiscoveryUrl($provider->getIssuer());
            $error = null;
            try {
                $configuration = $this->oidcDiscovery->fetchConfiguration($provider->getIssuer());
                $options = OidcDiscovery::buildProviderOptions($configuration, $options);
            } catch (DiscoveryException $exception) {
                $error = $exception->getMessage();
                $valid = false;
            }
            $io->definitionList(
                ['Issuer' => $provider->getIssuer()],
                ['Discovery' => sprintf('%s (%s)', $discoveryUrl, $error === null ? 'OK' : 'FAILED')],
            );
            if ($error !== null) {
                $io->error($error);
            }
        }

        $io->definitionList(
            ['Authorization endpoint' => $this->formatOption($options, 'urlAuthorize')],
            ['Token endpoint' => $this->formatOption($options, 'urlAccessToken')],
            ['User info endpoint' => $this->formatOption($options, 'urlResourceOwnerDetails')],
            ['PKCE' => $this->formatOption($options, 'pkceMethod', 'off')],
        );

        return $valid;
    }

    /**
     * The redirect URIs do not depend on the provider: one per backend and one per site language.
     *
     * @return list<array{string, string}>
     * @throws RouteNotFoundException
     */
    private function buildRedirectUris(ProviderConfiguration $provider, ?string $baseUrl): array
    {
        $redirectUris = [];
        $hasBackendRedirectUris = false;
        if ($provider->hasScope(Oauth2ProviderManager::SCOPE_BACKEND)) {
            $redirectUris = $this->buildBackendRedirectUris($baseUrl);
        }
        if ($provider->hasScope(Oauth2ProviderManager::SCOPE_FRONTEND)) {
            foreach ($this->siteFinder->getAllSites() as $site) {
                foreach ($site->getLanguages() as $language) {
                    $request = (new ServerRequest($language->getBase()))
                        ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
                        ->withAttribute('site', $site)
                        ->withAttribute('language', $language);
                    if (!$this->oauth2ProviderManager->hasFrontendProvider($provider->getIdentifier(), $request)) {
                        continue;
                    }
                    $redirectUris[] = [
                        sprintf('Frontend login and linking (%s, %s)', $site->getIdentifier(), $language->getTitle()),
                        $this->callbackUriBuilder->build(UserScope::Frontend, AuthorizationPurpose::Login, $request),
                    ];
                }
            }
        }
        return $redirectUris;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    private function formatOption(array $options, string $key, string $default = '(not set)'): string
    {
        $value = $options[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * The backend URI builder needs a backend request for the entry point; the CLI has none.
     *
     * @return list<array{string, string}>
     */
    private function buildBackendRedirectUris(?string $baseUrl): array
    {
        $base = new Uri($baseUrl ?? 'http://localhost');
        $serverParams = [
            'HTTP_HOST' => $base->getAuthority(),
            'HTTPS' => $base->getScheme() === 'https' ? 'on' : 'off',
            'SCRIPT_NAME' => rtrim($base->getPath(), '/') . '/index.php',
        ];
        $previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest($base, 'GET', null, [], $serverParams))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', new NormalizedParams(
                $serverParams,
                [],
                Environment::getPublicPath() . '/index.php',
                Environment::getPublicPath()
            ));
        try {
            $uris = [
                ['Backend login', $this->callbackUriBuilder->build(UserScope::Backend, AuthorizationPurpose::Login)],
                ['Backend linking', $this->callbackUriBuilder->build(UserScope::Backend, AuthorizationPurpose::Link)],
            ];
        } finally {
            $GLOBALS['TYPO3_REQUEST'] = $previousRequest;
        }
        if ($baseUrl !== null) {
            return $uris;
        }
        return array_map(
            static fn(array $row): array => [$row[0], (string)(new Uri($row[1]))->withScheme('')->withHost('')->withPort(null)],
            $uris
        );
    }
}
