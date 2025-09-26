<?php
declare(strict_types=1);

$ROOT = dirname(__DIR__); // /app/src

require_once $ROOT . '/lib/crm/DTO.php';
require_once $ROOT . '/lib/crm/CRMReadProviderInterface.php';
require_once $ROOT . '/lib/crm/SalesforceReadProvider.php';

final class ProviderFactoryRead {
  private static function resolveTenantFromUser(string $userRef): string {
    // Try dynamic resolution first
    $url = 'http://localhost/auth_sf_status.php?provider=salesforce&userId=' . rawurlencode($userRef);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp !== false && $code === 200) {
      $j = json_decode($resp, true);
      if (is_array($j) && !empty($j['tenantId'])) {
        return (string)$j['tenantId'];
      }
    }

    // Fallback to env (safe default for single-tenant testing)
    $env = getenv('TENANT_SF_ORG_ID');
    if (!$env) {
      throw new \RuntimeException('TENANT_SF_ORG_ID not set and tenant resolver failed');
    }
    return $env;
  }

  public static function salesforce(string $userRef): CRMReadProviderInterface {
    $tenant = self::resolveTenantFromUser($userRef);
    return new SalesforceReadProvider($tenant);
  }
}
