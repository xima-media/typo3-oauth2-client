<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Identity;

use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use Waldhacker\Oauth2Client\Backend\DataHandling\DataHandlerHook;
use Waldhacker\Oauth2Client\Database\Query\Restriction\Oauth2BeUserProviderConfigurationRestriction;
use Waldhacker\Oauth2Client\Database\Query\Restriction\Oauth2FeUserProviderConfigurationRestriction;

/**
 * Finds, links and unlinks remote identities (provider id + remote user id) of
 * backend and frontend users. Frontend identities are scoped to the storage
 * folder of the user: one remote user may be linked to one fe_users row per folder.
 *
 * @api
 */
final readonly class IdentityService
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private LoggerInterface $logger,
    ) {}

    /**
     * The enabled user linked to this identity. Null if no user or several users hold it.
     * Several identity rows pointing to the same user count as one match.
     *
     * @param int|null $storagePid Required for frontend users, must be null for backend users
     * @return array<string, mixed>|null The full user row
     */
    public function findUser(UserScope $scope, string $provider, string $identifier, ?int $storagePid = null): ?array
    {
        $this->assertStoragePid($scope, $storagePid);
        if (!$this->isValidIdentity($provider, $identifier)) {
            return null;
        }

        $users = array_column($this->findUsersHoldingIdentity($scope, $provider, $identifier, $storagePid, true), null, 'uid');
        if (count($users) > 1) {
            $this->logger->warning('OAuth2 identity is linked to more than one user', [
                'provider' => $provider,
                'remoteId' => $identifier,
                'scope' => $scope->value,
                'userUids' => array_keys($users),
            ]);
            return null;
        }

        return $users === [] ? null : reset($users);
    }

    /**
     * True if any non-deleted user holds this identity, also a disabled or expired one.
     *
     * @param int|null $storagePid Required for frontend users, must be null for backend users
     */
    public function isLinked(UserScope $scope, string $provider, string $identifier, ?int $storagePid = null): bool
    {
        $this->assertStoragePid($scope, $storagePid);
        if (!$this->isValidIdentity($provider, $identifier)) {
            return false;
        }

        return $this->findUsersHoldingIdentity($scope, $provider, $identifier, $storagePid, false) !== [];
    }

    /**
     * Links the identity to the user. Linking an identity the user already holds changes nothing.
     *
     * @throws IdentityAlreadyLinkedException if another non-deleted user holds the identity
     *         (frontend: another user in the same storage folder)
     * @throws \InvalidArgumentException on an empty provider or identifier, or if the user does not exist
     */
    public function link(UserScope $scope, string $provider, string $identifier, int $userUid): void
    {
        $this->assertValidIdentity($provider, $identifier);

        $connection = $this->connectionPool->getConnectionForTable($this->identityTable($scope));
        $connection->transactional(function () use ($connection, $scope, $provider, $identifier, $userUid): void {
            $user = $this->findUserByUid($scope, $userUid);
            if ($user === null) {
                throw new \InvalidArgumentException(
                    sprintf('There is no %s user with uid %d', $scope->value, $userUid),
                    1796300001
                );
            }
            $storagePid = $scope === UserScope::Frontend ? self::toInt($user['pid']) : null;
            $holderUids = array_map(
                self::toInt(...),
                array_column($this->findUsersHoldingIdentity($scope, $provider, $identifier, $storagePid, false), 'uid')
            );
            if (array_diff($holderUids, [$userUid]) !== []) {
                throw new IdentityAlreadyLinkedException(
                    sprintf('The identity of provider "%s" is already linked to another %s user', $provider, $scope->value),
                    1796300002
                );
            }
            if ($holderUids === []) {
                $connection->insert($this->identityTable($scope), [
                    'pid' => 0,
                    'crdate' => time(),
                    'tstamp' => time(),
                    'parentid' => $userUid,
                    'provider' => $provider,
                    'identifier' => $identifier,
                ]);
            }
            $this->updateCounter($scope, $userUid);
        });
    }

    /**
     * Removes the identity from the user. Unlinking an identity the user does not hold changes nothing.
     *
     * @throws \InvalidArgumentException on an empty provider or identifier
     */
    public function unlink(UserScope $scope, string $provider, string $identifier, int $userUid): void
    {
        $this->assertValidIdentity($provider, $identifier);

        $connection = $this->connectionPool->getConnectionForTable($this->identityTable($scope));
        $connection->transactional(function () use ($connection, $scope, $provider, $identifier, $userUid): void {
            $connection->delete(
                $this->identityTable($scope),
                ['parentid' => $userUid, 'provider' => $provider, 'identifier' => $identifier]
            );
            $this->updateCounter($scope, $userUid);
        });
    }

    /**
     * All identities of one provider that are linked to non-deleted users.
     * Pairs instead of a map: a remote user can be linked to one frontend user per storage folder.
     *
     * @param int|null $storagePid Required for frontend users, must be null for backend users
     * @return list<array{identifier: string, userUid: int}>
     */
    public function listIdentities(UserScope $scope, string $provider, ?int $storagePid = null): array
    {
        $this->assertStoragePid($scope, $storagePid);
        if ($provider === '' || $provider === DataHandlerHook::INVALID_TOKEN) {
            return [];
        }

        $qb = $this->createQueryBuilder($this->userTable($scope), false);
        $qb->select('i.identifier', 'u.uid')
            ->distinct()
            ->from($this->identityTable($scope), 'i')
            ->join('i', $this->userTable($scope), 'u', $qb->expr()->eq('i.parentid', $qb->quoteIdentifier('u.uid')))
            ->where(
                $qb->expr()->eq('i.provider', $qb->createNamedParameter($provider)),
                $qb->expr()->neq('i.identifier', $qb->createNamedParameter(DataHandlerHook::INVALID_TOKEN)),
                $qb->expr()->neq('i.identifier', $qb->createNamedParameter(''))
            )
            ->orderBy('i.identifier')
            ->addOrderBy('u.uid');
        if ($storagePid !== null) {
            $qb->andWhere($qb->expr()->eq('u.pid', $qb->createNamedParameter($storagePid, ParameterType::INTEGER)));
        }

        $identities = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $identities[] = ['identifier' => self::toString($row['identifier']), 'userUid' => self::toInt($row['uid'])];
        }
        return $identities;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findUsersHoldingIdentity(
        UserScope $scope,
        string $provider,
        string $identifier,
        ?int $storagePid,
        bool $onlyEnabledUsers
    ): array {
        $qb = $this->createQueryBuilder($this->userTable($scope), $onlyEnabledUsers);
        $qb->select('u.*')
            ->from($this->identityTable($scope), 'i')
            ->join('i', $this->userTable($scope), 'u', $qb->expr()->eq('i.parentid', $qb->quoteIdentifier('u.uid')))
            ->where(
                $qb->expr()->eq('i.provider', $qb->createNamedParameter($provider)),
                $qb->expr()->eq('i.identifier', $qb->createNamedParameter($identifier))
            )
            ->orderBy('u.uid');
        if ($storagePid !== null) {
            $qb->andWhere($qb->expr()->eq('u.pid', $qb->createNamedParameter($storagePid, ParameterType::INTEGER)));
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUserByUid(UserScope $scope, int $userUid): ?array
    {
        $qb = $this->createQueryBuilder($this->userTable($scope), false);
        $user = $qb->select('*')
            ->from($this->userTable($scope))
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($userUid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAssociative();

        return $user === false ? null : $user;
    }

    private function updateCounter(UserScope $scope, int $userUid): void
    {
        $qb = $this->createQueryBuilder($this->identityTable($scope), false);
        $count = self::toInt($qb->count('uid')
            ->from($this->identityTable($scope))
            ->where($qb->expr()->eq('parentid', $qb->createNamedParameter($userUid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchOne());
        $this->connectionPool->getConnectionForTable($this->userTable($scope))->update(
            $this->userTable($scope),
            ['tx_oauth2_client_configs' => $count],
            ['uid' => $userUid]
        );
    }

    /**
     * Default restrictions hide deleted, disabled and expired users. The enforced identity restrictions
     * of this extension limit rows to the logged-in user (none at login or in CLI) and must not apply here.
     */
    private function createQueryBuilder(string $table, bool $onlyEnabledUsers): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $restrictions = $qb->getRestrictions();
        if (!$onlyEnabledUsers) {
            $restrictions->removeAll()->add(new DeletedRestriction());
        }
        $restrictions
            ->removeByType(Oauth2BeUserProviderConfigurationRestriction::class)
            ->removeByType(Oauth2FeUserProviderConfigurationRestriction::class);

        return $qb;
    }

    private function assertStoragePid(UserScope $scope, ?int $storagePid): void
    {
        if ($scope === UserScope::Frontend && $storagePid === null) {
            throw new \InvalidArgumentException('Frontend identities need a storage pid', 1796300003);
        }
        if ($scope === UserScope::Backend && $storagePid !== null) {
            throw new \InvalidArgumentException('Backend identities have no storage pid', 1796300004);
        }
    }

    private function assertValidIdentity(string $provider, string $identifier): void
    {
        if (!$this->isValidIdentity($provider, $identifier)) {
            throw new \InvalidArgumentException('Provider and identifier must not be empty or invalidated', 1796300005);
        }
    }

    private function isValidIdentity(string $provider, string $identifier): bool
    {
        return $provider !== ''
            && $identifier !== ''
            && $provider !== DataHandlerHook::INVALID_TOKEN
            && $identifier !== DataHandlerHook::INVALID_TOKEN;
    }

    private function userTable(UserScope $scope): string
    {
        return match ($scope) {
            UserScope::Backend => 'be_users',
            UserScope::Frontend => 'fe_users',
        };
    }

    private function identityTable(UserScope $scope): string
    {
        return match ($scope) {
            UserScope::Backend => 'tx_oauth2_beuser_provider_configuration',
            UserScope::Frontend => 'tx_oauth2_feuser_provider_configuration',
        };
    }

    private static function toInt(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int)$value : 0;
    }

    private static function toString(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }
}
