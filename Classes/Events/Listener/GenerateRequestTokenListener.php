<?php

declare(strict_types=1);

/*
 * This file is part of the OAuth2 Client extension for TYPO3
 * - (c) 2021 waldhacker UG (haftungsbeschränkt)
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Waldhacker\Oauth2Client\Events\Listener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\Event\BeforeRequestTokenProcessedEvent;
use TYPO3\CMS\Core\Security\RequestToken;
use Waldhacker\Oauth2Client\Backend\LoginProvider\Oauth2LoginProvider;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;
use Waldhacker\Oauth2Client\Session\SessionManager;

/**
 * OAuth2 callbacks and frontend login links cannot carry the core request token.
 * Every other login, password logins in particular, keeps the core check.
 */
class GenerateRequestTokenListener
{
    public function __construct(
        private readonly SessionManager $sessionManager,
        private readonly Oauth2ProviderManager $oauth2ProviderManager,
        private readonly RequestStates $requestStates,
    ) {
    }

    public function __invoke(BeforeRequestTokenProcessedEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->isCallbackOfThisSession($request) && !$this->isFrontendAuthorizationStart($request)) {
            return;
        }

        $event->setRequestToken(RequestToken::create('core/user-auth/' . strtolower($event->getUser()->loginType)));
    }

    /**
     * Only the browser that started the authorization holds its state in the OAuth2 session.
     */
    private function isCallbackOfThisSession(ServerRequestInterface $request): bool
    {
        $queryParameters = $request->getQueryParams();
        $isCallback = ($queryParameters['loginProvider'] ?? null) === Oauth2LoginProvider::PROVIDER_ID
            || $this->requestStates->isCurrentAction(RequestStates::ACTION_LOGIN_VERIFY, $request);
        if (!$isCallback || (!isset($queryParameters['state']) && !isset($queryParameters['code']))) {
            return false;
        }

        $storedState = $this->sessionManager->getSessionData(SessionManager::SESSION_NAME_STATE, $request);
        if (!is_string($storedState) || $storedState === '') {
            return false;
        }

        $state = $queryParameters['state'] ?? null;
        if (is_string($state) && hash_equals($storedState, $state)) {
            return true;
        }

        // Without a token the authentication services do not run, so the failed callback consumes the state here
        $this->sessionManager->setAndSaveSessionData(SessionManager::SESSION_NAME_STATE, null, $request);
        return false;
    }

    /**
     * Credentials would reach the core password authentication if the provider cannot be used.
     */
    private function isFrontendAuthorizationStart(ServerRequestInterface $request): bool
    {
        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody) && (!empty($parsedBody['user']) || !empty($parsedBody['pass']))) {
            return false;
        }

        $providerId = $request->getAttribute('oauth2.requestedProvider');
        return is_string($providerId)
            && $this->requestStates->isCurrentAction(RequestStates::ACTION_LOGIN_AUTHORIZE, $request)
            && $this->oauth2ProviderManager->hasFrontendProvider($providerId, $request);
    }
}
