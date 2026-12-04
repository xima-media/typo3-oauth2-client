<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Middleware\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Session\Backend\Exception\SessionNotCreatedException;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Backend\LoginProvider\Oauth2LoginProvider;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\Oauth2Service;

/**
 * Turns a provider callback to the backend login into a core login attempt, but only if it
 * matches the pending authorization of the session.
 */
class BeforeAuthenticationHandler implements MiddlewareInterface
{
    public function __construct(private readonly Oauth2Service $oauth2Service) {}

    /**
     * @throws SessionNotCreatedException
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = $request->getAttribute('route');
        $queryParameters = $request->getQueryParams();
        if (
            $route instanceof Route
            && $route->getOption('_identifier') === 'login'
            && $this->oauth2Service->isCallback($queryParameters)
        ) {
            $callback = $this->oauth2Service->resolveCallback(
                $request,
                UserScope::Backend,
                [AuthorizationPurpose::Login],
                $queryParameters
            );
            // TYPO3\CMS\Core\Authentication\BackendUserAuthentication->formfield_status starts the core login;
            // commandLI alone makes the login form report a failed attempt
            unset($queryParameters['login_status']);
            $queryParameters['loginProvider'] = Oauth2LoginProvider::PROVIDER_ID;
            $queryParameters['commandLI'] = 'attempt';
            if ($callback !== null) {
                $queryParameters['login_status'] = 'login';
                $request = $request->withAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE, $callback);
            }
            $request = $request->withQueryParams($queryParameters);
        }

        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $handler->handle($request);
    }
}
