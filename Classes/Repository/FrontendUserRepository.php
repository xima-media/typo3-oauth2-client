<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Repository;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Waldhacker\Oauth2Client\Backend\DataHandling\DataHandlerHook;
use Waldhacker\Oauth2Client\Database\Query\Restriction\Oauth2FeUserProviderConfigurationRestriction;

/**
 * @internal Use \Waldhacker\Oauth2Client\Identity\IdentityService
 */
class FrontendUserRepository
{
    private const OAUTH2_FE_CONFIG_TABLE = 'tx_oauth2_feuser_provider_configuration';

    public function __construct(
        private readonly ConnectionPool $connectionPool
    ) {}

    /**
     * @throws Exception
     */
    public function getActiveProviders(int $userid): array
    {
        $userWithEditRightsColumn = $GLOBALS['TCA'][
            self::OAUTH2_FE_CONFIG_TABLE
        ]['ctrl']['enablecolumns']['fe_user'] ?? 'parentid';

        $qb = $this->connectionPool->getQueryBuilderForTable('fe_users');
        $qb->getRestrictions()->removeByType(Oauth2FeUserProviderConfigurationRestriction::class);
        $result = $qb->select('config.*')
            ->from(self::OAUTH2_FE_CONFIG_TABLE, 'config')
            ->join('config', 'fe_users', 'fe_users', 'config.' . $userWithEditRightsColumn . '=fe_users.uid')
            ->where(
                $qb->expr()->and(
                    $qb->expr()->eq('fe_users.uid', $qb->createNamedParameter($userid, ParameterType::INTEGER)),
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
