<?php
declare(strict_types=1);

/**
 * Salesforce OAuth callback:
 * - Exchanges code for tokens
 * - Extracts Org Id (tenantId) from identity URL
 * - Stores encrypted tokens into oauth_tokens
 * - Verifies signed state and binds userId -> tenantId in tenant_bindings
 */

function http400($msg){ http_response_code(400); echo $msg; exit; }
function http500($msg){ http_response_code(500); echo $msg; exit; }

$code = $_GET['code'] ?? '';
$stateRaw = $_GET['state'] ?? '';
if ($code === '') http400('Missing code');

$clientId     = getenv('SF_CLIENT_ID');
$clientSecret = getenv('SF_CLIENT_SECRET');
$publicBase   = getenv('PUBLIC_BASE_URL'); // must match Connected App callback
if (!$clientId || !$clientSecret || !$publicBase) http500('Missing SF_CLIENT_ID/SF_CLIENT_SECRET/PUBLIC_BASE_URL');

$redirect = rtrim($publicBase, '/') . '/callback.php';

/* --- Exchange code for tokens --- */
$tokenResp = @file_get_contents(
  'https://login.salesforce.com/services/oauth2/token',
  false,
  stream_context_create([
    'http' => [
      'method'  => 'POST',
      'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
      'content' => http_build_query([
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri'  => $redirect,
      ]),
      'timeout' => 15,
    ]
  ])
);
$d = $tokenResp ? json_decode($tokenResp, true) : null;
if (!is_array($d)) http500('Token response not JSON');

$instance = $d['instance_url'] ?? null;
$refresh  = $d['refresh_token'] ?? null; // may be absent if already authorized
$access   = $d['access_token']  ?? null;
$identity = $d['id']            ?? null; // e.g., https://login.salesforce.com/id/ORGID/USERID

if (!$instance || !$access) {
  // show raw for debugging
  http500('Token missing fields: '.htmlspecialchars(json_encode($d)));
}

/* --- Determine tenantId (Salesforce Org Id) --- */
$tenantId = null;
if ($identity && preg_match('~^https?://[^/]+/id/([0-9A-Za-z]{15,18})/~', $identity, $m)) {
  $tenantId = $m[1];
}
if (!$tenantId) {
  // fallback to userinfo
  $ui = 'https://login.salesforce.com/services/oauth2/userinfo';
  $ch = curl_init($ui);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $access, 'Accept: application/json'],
    CURLOPT_TIMEOUT        => 10,
  ]);
  $body = curl_exec($ch);
  $codeHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($codeHttp === 200) {
    $uij = json_decode($body, true);
    if (!empty($uij['organization_id'])) $tenantId = $uij['organization_id'];
  }
}
if (!$tenantId) http500('Could not determine tenant org id');

/* --- Store encrypted tokens in oauth_tokens --- */
$key = getenv('TOKEN_ENC_KEY');
if (!$key) http500('Missing TOKEN_ENC_KEY');

$payload = json_encode([
  'instance_url'  => $instance,
  'access_token'  => $access,
  'refresh_token' => $refresh, // may be null
  'saved_at'      => time(),
], JSON_UNESCAPED_SLASHES);

$iv = substr(hash('sha256', $key, true), 0, 16);
$dataEnc = openssl_encrypt($payload, 'aes-256-ctr', $key, 0, $iv);

$dbHost = getenv('DB_HOST') ?: 'db';
$dbName = getenv('DB_NAME') ?: 'pb';
$dbUser = getenv('DB_USER') ?: 'pb';
$dbPass = getenv('DB_PASS') ?: 'pbpass';

try {
  $pdo = new PDO("mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
  ]);
  // REPLACE will insert or overwrite for this tenant_id
  $stmt = $pdo->prepare("REPLACE INTO oauth_tokens (tenant_id, data_enc) VALUES (?, ?)");
  $stmt->execute([$tenantId, $dataEnc]);
} catch (Throwable $e) {
  http500('DB save error: '.$e->getMessage());
}

/* --- Verify signed state and bind userId -> tenantId --- */
$bindOk = false;
$secret = getenv('TOKEN_SERVICE_SHARED_SECRET');

function b64url_decode_safe($s) {
  $r = strlen($s) % 4;
  if ($r) $s .= str_repeat('=', 4 - $r);
  return base64_decode(strtr($s, '-_', '+/'));
}

if ($secret && $stateRaw && strpos($stateRaw, '.') !== false) {
  list($p64, $s64) = explode('.', $stateRaw, 2);
  $calc = hash_hmac('sha256', $p64, $secret, true);
  if (hash_equals($calc, b64url_decode_safe($s64))) {
    $payload = json_decode(b64url_decode_safe($p64), true);
    if ($payload && isset($payload['userId'], $payload['exp']) && time() <= $payload['exp']) {
      $userId = $payload['userId'];

      try {
        $stmt2 = $pdo->prepare('
          INSERT INTO tenant_bindings (user_id, tenant_id)
          VALUES (?, ?)
          ON DUPLICATE KEY UPDATE tenant_id = VALUES(tenant_id), created_at = CURRENT_TIMESTAMP
        ');
        $stmt2->execute([$userId, $tenantId]);
        $bindOk = true;
      } catch (Throwable $e) {
        error_log('tenant_bindings upsert failed: '.$e->getMessage());
      }
    } else {
      error_log('state payload invalid/expired');
    }
  } else {
    error_log('state signature mismatch');
  }
} else {
  error_log('no/invalid state for binding');
}

echo "Connected! You can close this window.";
