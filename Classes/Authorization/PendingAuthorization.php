<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Authorization;

use Waldhacker\Oauth2Client\Identity\UserScope;

/**
 * An authorization request sent to a provider, kept in the OAuth2 session until its callback arrives.
 *
 * @internal
 */
final readonly class PendingAuthorization
{
    public function __construct(
        public string $providerId,
        public UserScope $scope,
        public AuthorizationPurpose $purpose,
        public string $redirectUri,
        public string $state,
        public ?string $pkceCode = null,
    ) {}

    /**
     * Session data is unserialized without classes, so the record is a plain array.
     *
     * @return array{providerId: string, scope: string, purpose: string, redirectUri: string, state: string, pkceCode: ?string}
     */
    public function toArray(): array
    {
        return [
            'providerId' => $this->providerId,
            'scope' => $this->scope->value,
            'purpose' => $this->purpose->value,
            'redirectUri' => $this->redirectUri,
            'state' => $this->state,
            'pkceCode' => $this->pkceCode,
        ];
    }

    public static function fromArray(mixed $record): ?self
    {
        if (!is_array($record)) {
            return null;
        }
        foreach (['providerId', 'scope', 'purpose', 'redirectUri', 'state'] as $key) {
            if (!is_string($record[$key] ?? null) || $record[$key] === '') {
                return null;
            }
        }
        $scope = UserScope::tryFrom($record['scope']);
        $purpose = AuthorizationPurpose::tryFrom($record['purpose']);
        $pkceCode = $record['pkceCode'] ?? null;
        if ($scope === null || $purpose === null || ($pkceCode !== null && (!is_string($pkceCode) || $pkceCode === ''))) {
            return null;
        }

        return new self($record['providerId'], $scope, $purpose, $record['redirectUri'], $record['state'], $pkceCode);
    }
}
