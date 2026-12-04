<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Service;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Identity\UserScope;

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
    public function build(UserScope $scope, AuthorizationPurpose $purpose, ?ServerRequestInterface $request = null): string
    {
        if ($scope === UserScope::Frontend) {
            return $this->siteService->buildCallbackUri($request);
        }
        $route = $purpose === AuthorizationPurpose::Login ? 'login' : 'oauth2_registration_authorize';
        return (string)$this->uriBuilder->buildUriFromRoute($route, [], UriBuilder::ABSOLUTE_URL);
    }
}
