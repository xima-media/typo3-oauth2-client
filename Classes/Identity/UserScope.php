<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Identity;

/**
 * @api
 */
enum UserScope: string
{
    case Backend = 'backend';
    case Frontend = 'frontend';
}
