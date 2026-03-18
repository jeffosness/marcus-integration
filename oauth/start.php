<?php
declare(strict_types=1);

// oauth/start.php — verifies signed state, preserves env, forces consent, requests refresh_token

function http400($m){ http_response_code(400); echo $m; exit; }
function http500($m){ http_response_code(500); echo $m; exit; }

if (!function_exists('b64url_decode_safe')) {
  function b64url_decode_safe(string $s): string {
    $r = strlen($s) % 4;
    if ($r) $s .= str_repeat('=', 4 - $r);
    return base64_decode(strtr($s, '-_', '+/'));
  }
}

$clientId   = getenv('SF_CLIENT_ID');
$public     = getenv('PUBLIC_BASE_URL');
$loginBase  = getenv('SF_LOGIN_BASE') ?: 'https://login.salesforce.com';
$secret     = getenv('TOKEN_SERVICE_SHARED_SECRET');

if (!$clientId)  http500('Missing SF_CLIENT_ID');
if (!$public)    http500('Missing PUBLIC_BASE_URL');
if (!$secret)    http500('Missing TOKEN_SERVICE_SHARED_SECRET');

$redirect = rtrim($public, '/') . '/callback.php';
$stateRaw = $_GET['state'] ?? '';
if ($stateRaw === '' || strpos($stateRaw, '.') === false) {
  http400('Missing or invalid state');
}

// Verify HMAC of state created in auth_sf_begin.php (payload64url . sig64url)
[$p64, $s64] = explode('.', $stateRaw, 2);
$sigCalc = hash_hmac('sha256', $p64, $secret, true);
if (!hash_equals($sigCalc, b64url_decode_safe($s64))) {
  http400('State signature mismatch');
}
$payload = json_decode(b64url_decode_safe($p64), true);
if (!is_array($payload) || empty($payload['userId']) || empty($payload['iat']) || empty($payload['exp'])) {
  http400('State payload invalid');
}
if (time() > (int)$payload['exp']) {
  http400('State expired, please start again');
}

// Build Salesforce authorize URL — explicit scopes + prompt=consent to mint refresh_token
$params = [
  'response_type' => 'code',
  'client_id'     => $clientId,
  'redirect_uri'  => $redirect,
  'state'         => $stateRaw,
  'prompt'        => 'consent',
  'scope'         => 'api refresh_token', // ? important
];

header('Location: ' . rtrim($loginBase, '/') . '/services/oauth2/authorize?' . http_build_query($params), true, 302);
exit;
