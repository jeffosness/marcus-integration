<?php declare(strict_types=1);

require_once __DIR__ . '/CRMProviderInterface.php';
require_once __DIR__ . '/SalesforceProvider.php';
require_once __DIR__ . '/ProviderConfig.php';

final class ProviderFactory
{
    /**
     * Preferred: build from a typed config.
     */
    public static function makeFromConfig(ProviderConfig $cfg): CRMProviderInterface
    {
        switch ($cfg->key) {
            case 'salesforce':
            default:
                return new SalesforceProvider($cfg->tenantId, $cfg->apiVersion);
        }
    }

    /**
     * Convenience overload for legacy call-sites.
     * @param string $key        'salesforce', etc.
     * @param array  $options    ['tenantId' => '00D...', 'apiVersion' => 'v61.0']
     */
    public static function make(string $key, array $options = []): CRMProviderInterface
    {
        $tenantId   = $options['tenantId']   ?? (getenv('ORG') ?: '00D_UNKNOWN_TENANT');
        $apiVersion = $options['apiVersion'] ?? 'v61.0';
        $cfg = new ProviderConfig($key, $tenantId, $apiVersion);
        return self::makeFromConfig($cfg);
    }
}
