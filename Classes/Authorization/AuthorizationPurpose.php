<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Authorization;

/**
 * @internal
 */
enum AuthorizationPurpose: string
{
    case Login = 'login';
    case Link = 'link';
}
