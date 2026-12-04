<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Service;

use GuzzleHttp\Exception\GuzzleException;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Waldhacker\Oauth2Client\Exception\DiscoveryException;

/**
 * Reads the OpenID Connect discovery document of an issuer
 * (OpenID Connect Discovery 1.0, section 4).
 */
class OidcDiscovery
{
    private const CACHE_LIFETIME = 86400;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly FrontendInterface $cache,
    ) {}

    /**
     * GenericProvider options derived from the discovery document; configured options take precedence.
     *
     * @param array{authorization_endpoint: string, token_endpoint: string, userinfo_endpoint?: string} $configuration
     * @param array<array-key, mixed> $configuredOptions
     * @return array<array-key, mixed>
     * @throws DiscoveryException if neither the document nor the configuration has a user info endpoint
     */
    public static function buildProviderOptions(array $configuration, array $configuredOptions): array
    {
        $options = [
            'urlAuthorize' => $configuration['authorization_endpoint'],
            'urlAccessToken' => $configuration['token_endpoint'],
            'responseResourceOwnerId' => 'sub',
            'scopes' => ['openid', 'email', 'profile'],
            'scopeSeparator' => ' ',
            'pkceMethod' => 'S256',
        ];
        if (isset($configuration['userinfo_endpoint'])) {
            $options['urlResourceOwnerDetails'] = $configuration['userinfo_endpoint'];
        }
        $options = array_replace($options, $configuredOptions);
        if (!is_string($options['urlResourceOwnerDetails'] ?? null) || $options['urlResourceOwnerDetails'] === '') {
            throw new DiscoveryException(
                'The discovery document has no userinfo_endpoint: set options.urlResourceOwnerDetails',
                1796400005
            );
        }
        return $options;
    }

    /**
     * Cached; failed lookups are not cached.
     *
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, userinfo_endpoint?: string}&array<string, mixed>
     * @throws DiscoveryException
     */
    public function getConfiguration(string $issuer): array
    {
        $cacheIdentifier = 'discovery_' . sha1($issuer);
        $configuration = $this->cache->get($cacheIdentifier);
        if (is_array($configuration)) {
            /** @var array{issuer: string, authorization_endpoint: string, token_endpoint: string, userinfo_endpoint?: string}&array<string, mixed> $configuration */
            return $configuration;
        }
        $configuration = $this->fetchConfiguration($issuer);
        $this->cache->set($cacheIdentifier, $configuration, [], self::CACHE_LIFETIME);
        return $configuration;
    }

    /**
     * Uncached.
     *
     * @return array{issuer: string, authorization_endpoint: string, token_endpoint: string, userinfo_endpoint?: string}&array<string, mixed>
     * @throws DiscoveryException
     */
    public function fetchConfiguration(string $issuer): array
    {
        $url = self::buildDiscoveryUrl($issuer);
        try {
            $response = $this->requestFactory->request($url, 'GET', ['headers' => ['Accept' => 'application/json']]);
            $configuration = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (GuzzleException $exception) {
            throw new DiscoveryException(sprintf('%s is not reachable: %s', $url, $exception->getMessage()), 1796400001, $exception);
        } catch (\JsonException $exception) {
            throw new DiscoveryException(sprintf('%s returned no JSON: %s', $url, $exception->getMessage()), 1796400002, $exception);
        }
        if (!is_array($configuration)) {
            throw new DiscoveryException($url . ' returned no JSON object', 1796400002);
        }

        $discoveredIssuer = $configuration['issuer'] ?? null;
        if (!is_string($discoveredIssuer) || !self::isSameIssuer($issuer, $discoveredIssuer)) {
            throw new DiscoveryException(
                sprintf('%s reports the issuer "%s" instead of "%s"', $url, is_string($discoveredIssuer) ? $discoveredIssuer : '', $issuer),
                1796400003
            );
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $key) {
            if ($key === 'userinfo_endpoint' && !array_key_exists($key, $configuration)) {
                continue;
            }
            if (!self::isHttpUrl($configuration[$key] ?? null)) {
                throw new DiscoveryException(sprintf('%s has no valid %s', $url, $key), 1796400004);
            }
        }

        /** @var array{issuer: string, authorization_endpoint: string, token_endpoint: string, userinfo_endpoint?: string}&array<string, mixed> $configuration */
        return $configuration;
    }

    public static function buildDiscoveryUrl(string $issuer): string
    {
        return rtrim($issuer, '/') . '/.well-known/openid-configuration';
    }

    private static function isHttpUrl(mixed $value): bool
    {
        return is_string($value)
            && GeneralUtility::isValidUrl($value)
            && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true);
    }

    /**
     * Discovery requires an exact match; a missing or extra trailing slash is tolerated,
     * because providers like authentik publish issuers with one.
     */
    private static function isSameIssuer(string $configured, string $discovered): bool
    {
        return rtrim($configured, '/') === rtrim($discovered, '/');
    }
}
