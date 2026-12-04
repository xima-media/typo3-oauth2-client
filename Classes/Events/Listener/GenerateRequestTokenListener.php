<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Events\Listener;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\Event\BeforeRequestTokenProcessedEvent;
use TYPO3\CMS\Core\Security\RequestToken;
use Waldhacker\Oauth2Client\Authorization\AuthorizationCallback;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Frontend\RequestStates;
use Waldhacker\Oauth2Client\Service\Oauth2ProviderManager;

/**
 * OAuth2 callbacks and frontend login links cannot carry the core request token.
 * Every other login, password logins in particular, keeps the core check.
 */
class GenerateRequestTokenListener
{
    public function __construct(
        private readonly Oauth2ProviderManager $oauth2ProviderManager,
        private readonly RequestStates $requestStates,
    ) {}

    public function __invoke(BeforeRequestTokenProcessedEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->getRequestToken() instanceof RequestToken
            || (!$this->isLoginCallback($request) && !$this->isFrontendAuthorizationStart($request))
        ) {
            return;
        }

        $event->setRequestToken(RequestToken::create('core/user-auth/' . strtolower($event->getUser()->loginType)));
    }

    /**
     * The callback middlewares set the attribute only after the callback matched the pending authorization of the session.
     */
    private function isLoginCallback(ServerRequestInterface $request): bool
    {
        $callback = $request->getAttribute(RequestStates::AUTHORIZATION_ATTRIBUTE);
        return $callback instanceof AuthorizationCallback && $callback->authorization->purpose === AuthorizationPurpose::Login;
    }

    /**
     * Credentials would reach the core password authentication if the provider cannot be used.
     */
    private function isFrontendAuthorizationStart(ServerRequestInterface $request): bool
    {
        $parsedBody = $request->getParsedBody();
        foreach (['user', 'pass'] as $field) {
            // Read like AbstractUserAuthentication::getLoginFormData(), which is internal
            if (is_array($parsedBody) && is_string($parsedBody[$field] ?? null) && $parsedBody[$field] !== '') {
                return false;
            }
        }

        $providerId = $request->getAttribute('oauth2.requestedProvider');
        return is_string($providerId)
            && $this->requestStates->isCurrentAction(RequestStates::ACTION_LOGIN_AUTHORIZE, $request)
            && $this->oauth2ProviderManager->hasFrontendProvider($providerId, $request);
    }
}
