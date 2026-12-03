<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Unit\Identity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Waldhacker\Oauth2Client\Identity\UserScope;

final class IdentityServiceTest extends UnitTestCase
{
    private IdentityService $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects(self::never())->method(self::anything());
        $this->subject = new IdentityService($connectionPool, new NullLogger());
    }

    public static function wrongStoragePidDataProvider(): \Generator
    {
        foreach (['findUser', 'isLinked'] as $method) {
            yield $method . ': frontend without storage pid' => [$method, UserScope::Frontend, null, 1796300003];
            yield $method . ': backend with storage pid' => [$method, UserScope::Backend, 2, 1796300004];
        }
    }

    #[Test]
    #[DataProvider('wrongStoragePidDataProvider')]
    public function lookupsRejectAStoragePidThatDoesNotFitTheScope(
        string $method,
        UserScope $scope,
        ?int $storagePid,
        int $expectedCode
    ): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode($expectedCode);
        $this->subject->$method($scope, 'mock', 'linked', $storagePid);
    }

    #[Test]
    public function listIdentitiesRejectsAStoragePidThatDoesNotFitTheScope(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1796300003);
        $this->subject->listIdentities(UserScope::Frontend, 'mock');
    }

    public static function invalidIdentityDataProvider(): \Generator
    {
        yield 'empty provider' => ['', 'linked'];
        yield 'empty identifier' => ['mock', ''];
        yield 'invalidated provider' => ['_invalid_', 'linked'];
        yield 'invalidated identifier' => ['mock', '_invalid_'];
    }

    #[Test]
    #[DataProvider('invalidIdentityDataProvider')]
    public function invalidIdentitiesAreNeverLookedUp(string $provider, string $identifier): void
    {
        self::assertNull($this->subject->findUser(UserScope::Backend, $provider, $identifier));
        self::assertFalse($this->subject->isLinked(UserScope::Frontend, $provider, $identifier, 2));
    }

    #[Test]
    #[DataProvider('invalidIdentityDataProvider')]
    public function linkRejectsAnInvalidIdentity(string $provider, string $identifier): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1796300005);
        $this->subject->link(UserScope::Backend, $provider, $identifier, 1);
    }

    #[Test]
    #[DataProvider('invalidIdentityDataProvider')]
    public function unlinkRejectsAnInvalidIdentity(string $provider, string $identifier): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1796300005);
        $this->subject->unlink(UserScope::Frontend, $provider, $identifier, 1);
    }
}
