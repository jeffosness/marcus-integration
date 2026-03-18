<?php declare(strict_types=1);

$ROOT = dirname(__DIR__); // /app/src

require_once $ROOT . '/lib/crm/DTO.php';
require_once $ROOT . '/lib/crm/CRMProviderInterface.php';
require_once $ROOT . '/lib/crm/SalesforceProvider.php';

final class ProviderFactoryWrite {
  private static function resolveTenantFromUser(string $userRef): string {
    $base = getenv('AUTH_BASE_URL') ?: 'http://localhost:8081';
    $url  = rtrim($base, '/') . '/auth_sf_status.php?provider=salesforce&userId=' . rawurlencode($userRef);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>3]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code === 200 && $res) {
      $json = json_decode($res, true);
      if (isset($json['ok'], $json['tenantId']) && $json['ok'] === true) {
        return (string)$json['tenantId'];
      }
    }
    $env = getenv('TENANT_SF_ORG_ID');
    if (!$env) {
      throw new \RuntimeException('TENANT_SF_ORG_ID not set and tenant resolver failed');
    }
    return $env;
  }

  public static function salesforce(string $userRef): CRMProviderInterface {
    $tenant = self::resolveTenantFromUser($userRef);
    return new SalesforceProvider($tenant, getenv('SF_API_VERSION') ?: 'v61.0');
  }
}
