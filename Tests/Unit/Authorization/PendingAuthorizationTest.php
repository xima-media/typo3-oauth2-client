<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Unit\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Waldhacker\Oauth2Client\Authorization\AuthorizationPurpose;
use Waldhacker\Oauth2Client\Authorization\PendingAuthorization;
use Waldhacker\Oauth2Client\Identity\UserScope;

final class PendingAuthorizationTest extends UnitTestCase
{
    private const RECORD = [
        'providerId' => 'mock',
        'scope' => 'frontend',
        'purpose' => 'link',
        'redirectUri' => 'https://example.org/de/_oauth2',
        'state' => 'state',
        'pkceCode' => 'verifier',
    ];

    #[Test]
    public function theRecordSurvivesARoundTrip(): void
    {
        $authorization = new PendingAuthorization(
            'mock',
            UserScope::Frontend,
            AuthorizationPurpose::Link,
            'https://example.org/de/_oauth2',
            'state',
            'verifier'
        );

        self::assertSame(self::RECORD, $authorization->toArray());
        self::assertEquals($authorization, PendingAuthorization::fromArray($authorization->toArray()));
    }

    #[Test]
    public function aRecordWithoutPkceCodeIsValid(): void
    {
        $authorization = PendingAuthorization::fromArray(array_replace(self::RECORD, ['pkceCode' => null]));

        self::assertNotNull($authorization);
        self::assertNull($authorization->pkceCode);
        self::assertSame(UserScope::Frontend, $authorization->scope);
        self::assertSame(AuthorizationPurpose::Link, $authorization->purpose);
    }

    public static function invalidRecordDataProvider(): \Generator
    {
        yield 'no array' => ['state'];
        yield 'null' => [null];
        yield 'record of an earlier version' => [['state' => 'state', 'pkceCode' => 'verifier']];
        foreach (['providerId', 'scope', 'purpose', 'redirectUri', 'state'] as $key) {
            $record = self::RECORD;
            unset($record[$key]);
            yield 'missing ' . $key => [$record];
            yield 'empty ' . $key => [array_replace(self::RECORD, [$key => ''])];
            yield 'non-string ' . $key => [array_replace(self::RECORD, [$key => 1])];
        }
        yield 'unknown scope' => [array_replace(self::RECORD, ['scope' => 'cli'])];
        yield 'unknown purpose' => [array_replace(self::RECORD, ['purpose' => 'register'])];
        yield 'non-string pkce code' => [array_replace(self::RECORD, ['pkceCode' => ['verifier']])];
        yield 'empty pkce code' => [array_replace(self::RECORD, ['pkceCode' => ''])];
    }

    #[Test]
    #[DataProvider('invalidRecordDataProvider')]
    public function anInvalidRecordIsRejected(mixed $record): void
    {
        self::assertNull(PendingAuthorization::fromArray($record));
    }
}
