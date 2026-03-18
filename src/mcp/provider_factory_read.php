<?php
declare(strict_types=1);

$ROOT = dirname(__DIR__); // /app/src

require_once $ROOT . '/lib/crm/DTO.php';
require_once $ROOT . '/lib/crm/CRMReadProviderInterface.php';
require_once $ROOT . '/lib/crm/SalesforceReadProvider.php';
require_once $ROOT . '/lib/crm/HubSpotReadProvider.php';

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

  // ---------- HubSpot helpers (INSIDE the class) ----------
  private static function resolveTenantFromUserHS(string $userRef): string {
    // Try the internal status endpoint first (AUTH_BASE_URL or localhost)
    $baseCandidates = [];
    if ($env = getenv('AUTH_BASE_URL')) { if (trim($env) !== '') $baseCandidates[] = rtrim($env, '/'); }
    $baseCandidates[] = 'http://localhost';

    foreach ($baseCandidates as $base) {
      $url = $base . '/internal/auth_hs_status.php?userId=' . rawurlencode($userRef);
      $ch = curl_init($url);
      curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-Internal-Auth: ' . (getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '')],
      ]);
      $resp = curl_exec($ch);
      $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
      curl_close($ch);
      if ($http === 200 && $resp) {
        $j = json_decode($resp, true);
        if (is_array($j) && !empty($j['connected']) && !empty($j['tenantId'])) {
          return (string)$j['tenantId'];
        }
      }
    }

    // Fallback to env for single-tenant testing
    $env = getenv('TENANT_HS_PORTAL_ID');
    if (!$env) {
      throw new \RuntimeException('TENANT_HS_PORTAL_ID not set and HubSpot tenant resolver failed');
    }
    return $env;
  }

  public static function hubspot(string $userRef): CRMReadProviderInterface {
    $tenant = self::resolveTenantFromUserHS($userRef);
    return new HubSpotReadProvider($tenant);
  }
}
