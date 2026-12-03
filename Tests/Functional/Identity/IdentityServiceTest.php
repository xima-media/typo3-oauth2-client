<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional\Identity;

use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use Waldhacker\Oauth2Client\Database\Query\Restriction\Oauth2BeUserProviderConfigurationRestriction;
use Waldhacker\Oauth2Client\Database\Query\Restriction\Oauth2FeUserProviderConfigurationRestriction;
use Waldhacker\Oauth2Client\Identity\IdentityAlreadyLinkedException;
use Waldhacker\Oauth2Client\Identity\IdentityService;
use Waldhacker\Oauth2Client\Identity\UserScope;
use Waldhacker\Oauth2Client\Tests\Functional\AbstractFunctionalTestCase;
use Waldhacker\Oauth2Client\Tests\Functional\InMemoryLogger;

final class IdentityServiceTest extends AbstractFunctionalTestCase
{
    private IdentityService $subject;
    private InMemoryLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/BackendUsers.csv');
        $this->importCSVDataSet(__DIR__ . '/Fixtures/FrontendUsers.csv');
        $this->logger = new InMemoryLogger();
        $this->subject = new IdentityService($this->get(ConnectionPool::class), $this->logger);
    }

    #[Test]
    public function findUserReturnsTheBackendUserLinkedToTheIdentity(): void
    {
        self::assertSame(10, (int)($this->subject->findUser(UserScope::Backend, 'mock', 'linked')['uid'] ?? 0));
        self::assertSame([], $this->logger->records);
    }

    #[Test]
    public function findUserReturnsNoUserAndLogsAWarningIfTwoUsersHoldTheIdentity(): void
    {
        self::assertNull($this->subject->findUser(UserScope::Backend, 'mock', 'twice'));
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame(
            ['provider' => 'mock', 'remoteId' => 'twice', 'scope' => 'backend', 'userUids' => [11, 12]],
            $this->logger->records[0]['context']
        );
    }

    #[Test]
    public function findUserCountsSeveralRowsOfTheSameUserAsOneMatch(): void
    {
        self::assertSame(13, (int)($this->subject->findUser(UserScope::Backend, 'mock', 'same-twice')['uid'] ?? 0));
    }

    public static function identityWithoutEnabledBackendUserDataProvider(): \Generator
    {
        yield 'disabled user' => ['disabled', true];
        yield 'expired user' => ['expired', true];
        yield 'user not active yet' => ['not-yet-active', true];
        yield 'deleted user' => ['deleted', false];
        yield 'no user (parentid 0)' => ['orphan', false];
        yield 'unknown identity' => ['unknown', false];
    }

    #[Test]
    #[DataProvider('identityWithoutEnabledBackendUserDataProvider')]
    public function identityWithoutEnabledBackendUserIsNotFoundButCanBeLinked(string $identifier, bool $isLinked): void
    {
        self::assertNull($this->subject->findUser(UserScope::Backend, 'mock', $identifier));
        self::assertSame($isLinked, $this->subject->isLinked(UserScope::Backend, 'mock', $identifier));
    }

    #[Test]
    public function identityOfAnotherProviderIsNotFound(): void
    {
        self::assertNull($this->subject->findUser(UserScope::Backend, 'mock-be', 'linked'));
        self::assertFalse($this->subject->isLinked(UserScope::Backend, 'mock-be', 'linked'));
    }

    #[Test]
    public function invalidatedIdentitiesAreNeverFound(): void
    {
        self::assertNull($this->subject->findUser(UserScope::Backend, '_invalid_', '_invalid_'));
        self::assertNull($this->subject->findUser(UserScope::Backend, 'mock', '_invalid_'));
        self::assertNull($this->subject->findUser(UserScope::Backend, '_invalid_', 'linked'));
        self::assertFalse($this->subject->isLinked(UserScope::Backend, '_invalid_', '_invalid_'));
    }

    #[Test]
    public function findUserIsScopedToTheFrontendStorageFolder(): void
    {
        self::assertSame(1, (int)($this->subject->findUser(UserScope::Frontend, 'mock', 'linked', 2)['uid'] ?? 0));
        self::assertNull($this->subject->findUser(UserScope::Frontend, 'mock', 'other-folder', 2));
        self::assertSame(6, (int)($this->subject->findUser(UserScope::Frontend, 'mock', 'one-per-folder', 2)['uid'] ?? 0));
        self::assertSame(7, (int)($this->subject->findUser(UserScope::Frontend, 'mock', 'one-per-folder', 3)['uid'] ?? 0));
        self::assertNull($this->subject->findUser(UserScope::Frontend, 'mock', 'twice', 2));
        self::assertNull($this->subject->findUser(UserScope::Frontend, 'mock', 'disabled', 2));
        self::assertNull($this->subject->findUser(UserScope::Frontend, 'mock', 'deleted', 2));
    }

    #[Test]
    public function isLinkedIsScopedToTheFrontendStorageFolder(): void
    {
        self::assertFalse($this->subject->isLinked(UserScope::Frontend, 'mock', 'other-folder', 2));
        self::assertTrue($this->subject->isLinked(UserScope::Frontend, 'mock', 'other-folder', 3));
        self::assertTrue($this->subject->isLinked(UserScope::Frontend, 'mock', 'disabled', 2));
        self::assertFalse($this->subject->isLinked(UserScope::Frontend, 'mock', 'deleted', 2));
    }

    #[Test]
    public function linkWritesOneRowAndTheCounterWithoutABackendUserSession(): void
    {
        unset($GLOBALS['BE_USER']);

        $this->subject->link(UserScope::Backend, 'mock', 'new', 19);
        $this->subject->link(UserScope::Backend, 'mock', 'new', 19);

        self::assertSame([19], $this->parentIds('tx_oauth2_beuser_provider_configuration', 'new'));
        self::assertSame(1, $this->counter('be_users', 19));
        self::assertSame(19, (int)($this->subject->findUser(UserScope::Backend, 'mock', 'new')['uid'] ?? 0));
    }

    #[Test]
    public function linkKeepsTheRowsOfAnIdentityTheUserAlreadyHolds(): void
    {
        $this->subject->link(UserScope::Backend, 'mock', 'same-twice', 13);

        self::assertSame([13, 13], $this->parentIds('tx_oauth2_beuser_provider_configuration', 'same-twice'));
        self::assertSame(2, $this->counter('be_users', 13));
    }

    public static function identityHeldByAnotherBackendUserDataProvider(): \Generator
    {
        yield 'enabled user' => ['linked'];
        yield 'disabled user' => ['disabled'];
        yield 'expired user' => ['expired'];
    }

    #[Test]
    #[DataProvider('identityHeldByAnotherBackendUserDataProvider')]
    public function linkRejectsAnIdentityAnotherBackendUserHolds(string $identifier): void
    {
        try {
            $this->subject->link(UserScope::Backend, 'mock', $identifier, 19);
            self::fail('Expected ' . IdentityAlreadyLinkedException::class);
        } catch (IdentityAlreadyLinkedException) {
        }

        self::assertNotContains(19, $this->parentIds('tx_oauth2_beuser_provider_configuration', $identifier));
        self::assertSame(0, $this->counter('be_users', 19));
    }

    #[Test]
    public function linkIgnoresIdentityRowsOfDeletedUsers(): void
    {
        $this->subject->link(UserScope::Backend, 'mock', 'deleted', 19);

        self::assertSame(19, (int)($this->subject->findUser(UserScope::Backend, 'mock', 'deleted')['uid'] ?? 0));
    }

    #[Test]
    public function linkIsScopedToTheFrontendStorageFolderOfTheUser(): void
    {
        // "other-folder" is held by a user in folder 3, user 9 lives in folder 2
        $this->subject->link(UserScope::Frontend, 'mock', 'other-folder', 9);

        self::assertSame(9, (int)($this->subject->findUser(UserScope::Frontend, 'mock', 'other-folder', 2)['uid'] ?? 0));
        self::assertSame(2, (int)($this->subject->findUser(UserScope::Frontend, 'mock', 'other-folder', 3)['uid'] ?? 0));
        self::assertSame(1, $this->counter('fe_users', 9));

        $this->expectException(IdentityAlreadyLinkedException::class);
        $this->subject->link(UserScope::Frontend, 'mock', 'linked', 9);
    }

    public static function missingUserDataProvider(): \Generator
    {
        yield 'unknown backend user' => [UserScope::Backend, 999];
        yield 'deleted backend user' => [UserScope::Backend, 15];
        yield 'deleted frontend user' => [UserScope::Frontend, 8];
    }

    #[Test]
    #[DataProvider('missingUserDataProvider')]
    public function linkRejectsAMissingUser(UserScope $scope, int $userUid): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionCode(1796300001);
        $this->subject->link($scope, 'mock', 'new', $userUid);
    }

    #[Test]
    public function unlinkRemovesAllRowsOfTheIdentityFromTheUserAndUpdatesTheCounter(): void
    {
        $this->subject->unlink(UserScope::Backend, 'mock', 'same-twice', 13);

        self::assertSame([], $this->parentIds('tx_oauth2_beuser_provider_configuration', 'same-twice'));
        self::assertSame(0, $this->counter('be_users', 13));
    }

    #[Test]
    public function unlinkKeepsTheIdentityOfOtherUsers(): void
    {
        $this->subject->unlink(UserScope::Frontend, 'mock', 'one-per-folder', 6);
        $this->subject->unlink(UserScope::Frontend, 'mock', 'linked', 6);

        self::assertSame([7], $this->parentIds('tx_oauth2_feuser_provider_configuration', 'one-per-folder'));
        self::assertSame([1], $this->parentIds('tx_oauth2_feuser_provider_configuration', 'linked'));
        self::assertSame(0, $this->counter('fe_users', 6));
        self::assertSame(1, $this->counter('fe_users', 1));
    }

    #[Test]
    public function listIdentitiesReturnsTheIdentitiesOfNonDeletedBackendUsers(): void
    {
        self::assertSame(
            [
                ['identifier' => 'disabled', 'userUid' => 14],
                ['identifier' => 'expired', 'userUid' => 17],
                ['identifier' => 'linked', 'userUid' => 10],
                ['identifier' => 'not-yet-active', 'userUid' => 18],
                ['identifier' => 'same-twice', 'userUid' => 13],
                ['identifier' => 'twice', 'userUid' => 11],
                ['identifier' => 'twice', 'userUid' => 12],
            ],
            $this->subject->listIdentities(UserScope::Backend, 'mock')
        );
        self::assertSame([], $this->subject->listIdentities(UserScope::Backend, 'mock-be'));
    }

    #[Test]
    public function listIdentitiesIsScopedToTheFrontendStorageFolder(): void
    {
        self::assertSame(
            [
                ['identifier' => 'disabled', 'userUid' => 5],
                ['identifier' => 'linked', 'userUid' => 1],
                ['identifier' => 'one-per-folder', 'userUid' => 6],
                ['identifier' => 'twice', 'userUid' => 3],
                ['identifier' => 'twice', 'userUid' => 4],
            ],
            $this->subject->listIdentities(UserScope::Frontend, 'mock', 2)
        );
        self::assertSame(
            [
                ['identifier' => 'one-per-folder', 'userUid' => 7],
                ['identifier' => 'other-folder', 'userUid' => 2],
            ],
            $this->subject->listIdentities(UserScope::Frontend, 'mock', 3)
        );
    }

    /**
     * @return list<int>
     */
    private function parentIds(string $table, string $identifier): array
    {
        $qb = $this->queryBuilder($table);
        $rows = $qb->select('parentid')
            ->from($table)
            ->where(
                $qb->expr()->eq('provider', $qb->createNamedParameter('mock')),
                $qb->expr()->eq('identifier', $qb->createNamedParameter($identifier))
            )
            ->orderBy('parentid')
            ->executeQuery()
            ->fetchFirstColumn();
        return array_map('intval', $rows);
    }

    private function counter(string $table, int $uid): int
    {
        $qb = $this->queryBuilder($table);
        return (int)$qb->select('tx_oauth2_client_configs')
            ->from($table)
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchOne();
    }

    private function queryBuilder(string $table): QueryBuilder
    {
        $qb = $this->getConnectionPool()->getQueryBuilderForTable($table);
        $qb->getRestrictions()
            ->removeAll()
            ->removeByType(Oauth2BeUserProviderConfigurationRestriction::class)
            ->removeByType(Oauth2FeUserProviderConfigurationRestriction::class);
        return $qb;
    }
}
