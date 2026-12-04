<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Authorization;

/**
 * A provider callback that matched the pending authorization of the current session.
 *
 * @internal
 */
final readonly class AuthorizationCallback
{
    public function __construct(
        public PendingAuthorization $authorization,
        public string $code,
    ) {}
}
