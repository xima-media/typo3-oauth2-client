<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Middleware\Frontend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Session\Backend\Exception\SessionNotCreatedException;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Frontend\RedirectRequestService;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Service\Oauth2Service;
use Waldhacker\Oauth2Client\Service\SiteService;
use Waldhacker\Oauth2Client\Session\SessionManager;

class BeforeAuthenticationHandler implements MiddlewareInterface
{
    public function __construct(
        private readonly SessionManager $sessionManager,
        private readonly SiteService $siteService,
        private readonly RequestStates $requestStates,
        private readonly RedirectRequestService $redirectRequestService,
        private readonly Oauth2Service $oauth2Service,
    ) {}

    /**
     * @throws SessionNotCreatedException
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $mergedRequestedParameters = array_replace_recursive(
            $request->getQueryParams(),
            is_array($request->getParsedBody()) ? $request->getParsedBody() : []
        );
        $getParameters = $request->getQueryParams();

        // TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication->formfield_status
        $loginControllerIsRequested = ($mergedRequestedParameters['logintype'] ?? null) === 'login'
            || $this->requestStates->isCurrentController(RequestStates::CONTROLLER_LOGIN, $request);
        $registrationIsRequested = ($getParameters['tx_oauth2client']['action'] ?? null) === 'authorize';
        $oauth2FlowIsDone = $this->requestStates->isCurrentAction(RequestStates::ACTION_LOGIN_DONE, $request);

        if ($loginControllerIsRequested && $oauth2FlowIsDone && !$registrationIsRequested) {
            // we are here because of a sub-request from AfterAuthenticationHandler
            $request = $this->requestStates->removeCurrentController($request);
            $request = $this->requestStates->removeCurrentAction($request)
                ->withoutAttribute('oauth2.requestedProvider');
        } elseif (
            $this->oauth2Service->isCallback($getParameters)
            && $this->siteService->doesTheRemoteInstanceCallUsBack($request)
        ) {
            // A callback is never an authorization start, whatever else it carries
            $request = $this->resolveCallback($request);
        } elseif (
            $loginControllerIsRequested
            && !empty($mergedRequestedParameters['oauth2-provider'])
            && !$registrationIsRequested
        ) {
            // we are here because of a login request which should be performed by an oauth2 provider
            $request = $this->requestStates->setCurrentController(RequestStates::CONTROLLER_LOGIN, $request);
            $request = $this->requestStates->setCurrentAction(RequestStates::ACTION_LOGIN_AUTHORIZE, $request)
                ->withAttribute('oauth2.requestedProvider', $mergedRequestedParameters['oauth2-provider']);
            $GLOBALS['TYPO3_REQUEST'] = $request;

            $originalRequestData = $this->redirectRequestService->buildOriginalRequestData($request, true);
            $this->sessionManager->setAndSaveSessionData(
                SessionManager::SESSION_NAME_ORIGINAL_REQUEST,
                $originalRequestData,
                $request
            );
        } elseif ($registrationIsRequested && !$loginControllerIsRequested) {
            $request = $this->requestStates->setCurrentController(RequestStates::CONTROLLER_REGISTRATION, $request);
            $request = $this->requestStates->setCurrentAction(RequestStates::ACTION_REGISTRATION_AUTHORIZE, $request);
        }

        return $handler->handle($request);
    }

    /**
     * Only a callback that matched the session reaches the core login or the registration; any other
     * ends in AfterAuthenticationHandler, which sends the user back to where the flow started.
     *
     * @throws SessionNotCreatedException
     */
    private function resolveCallback(ServerRequestInterface $request): ServerRequestInterface
    {
        $queryParameters = $request->getQueryParams();
        $callback = $this->oauth2Service->resolveCallback(
            $request,
            UserScope::Frontend,
            [AuthorizationPurpose::Login, AuthorizationPurpose::Link],
            $queryParameters
        );
        // TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication->formfield_status
        unset($queryParameters['logintype']);
        if ($callback === null) {
            $request = $this->requestStates->setCurrentController(RequestStates::CONTROLLER_LOGIN, $request);
            $request = $this->requestStates->setCurrentAction(RequestStates::ACTION_CALLBACK_FAILED, $request);
        } elseif ($callback->authorization->purpose === AuthorizationPurpose::Link) {
            $request = $this->requestStates->setCurrentController(RequestStates::CONTROLLER_REGISTRATION, $request);
            $request = $this->requestStates->setCurrentAction(RequestStates::ACTION_REGISTRATION_VERIFY, $request)
                ->withAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE, $callback);
        } else {
            $queryParameters['logintype'] = 'login';
            $request = $this->requestStates->setCurrentController(RequestStates::CONTROLLER_LOGIN, $request);
            $request = $this->requestStates->setCurrentAction(RequestStates::ACTION_LOGIN_VERIFY, $request)
                ->withAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE, $callback);
        }
        $request = $request->withQueryParams($queryParameters);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        return $request;
    }
}
