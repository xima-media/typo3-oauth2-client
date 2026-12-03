<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Repository;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Waldhacker\Oauth2Client\Backend\DataHandling\DataHandlerHook;

/**
 * @internal Use \Waldhacker\Oauth2Client\Identity\IdentityService
 */
class BackendUserRepository
{
    private const OAUTH2_BE_CONFIG_TABLE = 'tx_oauth2_beuser_provider_configuration';

    public function __construct(
        private readonly ConnectionPool $connectionPool
    ) {}

    /**
     * @throws Exception
     */
    public function getActiveProviders(int $userid): array
    {
        $userWithEditRightsColumn = $GLOBALS['TCA'][
            self::OAUTH2_BE_CONFIG_TABLE
        ]['ctrl']['enablecolumns']['be_user'] ?? 'parentid';

        $qb = $this->connectionPool->getQueryBuilderForTable('be_users');
        $result = $qb->select('config.*')
            ->from(self::OAUTH2_BE_CONFIG_TABLE, 'config')
            ->join('config', 'be_users', 'be_users', 'config.' . $userWithEditRightsColumn . '=be_users.uid')
            ->where(
                $qb->expr()->and(
                    $qb->expr()->eq('be_users.uid', $qb->createNamedParameter($userid, ParameterType::INTEGER)),
                    $qb->expr()->neq('config.identifier', $qb->createNamedParameter(DataHandlerHook::INVALID_TOKEN)),
                    $qb->expr()->neq('config.provider', $qb->createNamedParameter(DataHandlerHook::INVALID_TOKEN))
                )
            )
            ->executeQuery();

        $result = $result->fetchAllAssociative();

        $keys = array_column($result, 'provider');
        return array_combine($keys, $result);
    }
}
