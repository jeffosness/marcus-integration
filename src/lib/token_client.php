<?php
declare(strict_types=1);
/* (paste the function from above here) */
function get_fresh_token(string $tenantId): array {
    $secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
    if ($secret === '') {
        throw new RuntimeException('Missing TOKEN_SERVICE_SHARED_SECRET env var');
    }
    $base = getenv('TOKEN_SERVICE_URL') ?: 'http://localhost:8081';
    $url = rtrim($base, '/') . '/internal/token.php?tenantId=' . urlencode($tenantId) . '&secret=' . urlencode($secret);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('token_service_curl_error: ' . $err);
    }
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode($resp, true);
    if ($http !== 200) {
        $errDetail = is_array($json) && isset($json['error']) ? $json : $resp;
        throw new RuntimeException('token_service_error_http_' . $http . ': ' . json_encode($errDetail));
    }
    if (!is_array($json) || empty($json['access_token']) || empty($json['instance_url'])) {
        throw new RuntimeException('token_service_invalid_response: ' . $resp);
    }
    return $json;
}

/**
 * Return a HubSpot access token for a given tenant_id using the token-service HTTP endpoint,
 * mirroring Salesforce get_fresh_token() but for provider=hubspot.
 * Expected minimal shape: ['access_token' => '...'].
 */
function get_fresh_token_hubspot(string $tenant_id): array {
    $secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
    if ($secret === '') {
        throw new RuntimeException('Missing TOKEN_SERVICE_SHARED_SECRET env var');
    }

    $base = getenv('TOKEN_SERVICE_URL') ?: 'http://localhost:8081';
    $url = rtrim($base, '/') . '/internal/token.php'
        . '?provider=hubspot'
        . '&tenantId=' . urlencode($tenant_id);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'X-Internal-Auth: ' . $secret],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('token_service_curl_error: ' . $err);
    }
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = json_decode($resp, true);

    if ($http !== 200) {
        $errDetail = is_array($json) && isset($json['error']) ? $json : $resp;
        throw new RuntimeException('token_service_error_http_' . $http . ': ' . json_encode($errDetail));
    }

    if (!is_array($json) || empty($json['access_token'])) {
        throw new RuntimeException('token_service_invalid_response: ' . $resp);
    }

    return [
        'access_token' => (string)$json['access_token'],
        'expires_at'   => isset($json['expires_at']) ? (int)$json['expires_at'] : null,
    ];
}
