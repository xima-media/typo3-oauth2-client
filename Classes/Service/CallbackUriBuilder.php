<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Service;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use Waldhacker\Oauth2Client\Backend\LoginProvider\Oauth2LoginProvider;

/**
 * The redirect URIs a provider calls back; each must be registered at the provider.
 *
 * @internal
 */
class CallbackUriBuilder
{
    public function __construct(
        private readonly UriBuilder $uriBuilder,
        private readonly SiteService $siteService,
    ) {}

    /**
     * @throws RouteNotFoundException
     */
    public function buildBackendLoginUri(string $providerId): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute('login', [
            'loginProvider' => Oauth2LoginProvider::PROVIDER_ID,
            'oauth2-provider' => $providerId,
            // TYPO3\CMS\Core\Authentication\BackendUserAuthentication->formfield_status
            'login_status' => 'login',
            'commandLI' => 'attempt',
        ], UriBuilder::ABSOLUTE_URL);
    }

    /**
     * @throws RouteNotFoundException
     */
    public function buildBackendLinkingUri(string $providerId): string
    {
        return (string)$this->uriBuilder->buildUriFromRoute('oauth2_registration_authorize', [
            'oauth2-provider' => $providerId,
            'action' => 'callback',
        ], UriBuilder::ABSOLUTE_URL);
    }

    public function buildFrontendLoginUri(string $providerId, ?ServerRequestInterface $request = null): string
    {
        return $this->siteService->buildCallbackUri([
            'oauth2-provider' => $providerId,
            // TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication->formfield_status
            'logintype' => 'login',
        ], $request);
    }

    public function buildFrontendLinkingUri(string $providerId, ?ServerRequestInterface $request = null): string
    {
        return $this->siteService->buildCallbackUri([
            'oauth2-provider' => $providerId,
            'tx_oauth2client' => [
                'action' => 'verify',
            ],
        ], $request);
    }
}
