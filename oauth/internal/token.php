<?php
declare(strict_types=1);
header('Content-Type: application/json');

// --- AuthN via shared secret ---
$provided = $_GET['secret'] ?? '';
$expected = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
if (!$expected || !hash_equals($expected, $provided)) {
  http_response_code(401);
  echo json_encode(['error' => 'unauthorized']);
  exit;
}

// --- Inputs ---
$tenantId = trim((string)($_GET['tenantId'] ?? ''));
if ($tenantId === '') {
  http_response_code(400);
  echo json_encode(['error' => 'missing_tenantId']);
  exit;
}

// --- Env sanity ---
$dbHost = getenv('DB_HOST'); $dbName = getenv('DB_NAME'); $dbUser = getenv('DB_USER'); $dbPass = getenv('DB_PASS');
$sfClientId = getenv('SF_CLIENT_ID'); $sfClientSecret = getenv('SF_CLIENT_SECRET');
$encKey = getenv('TOKEN_ENC_KEY');
if (!$dbHost || !$dbName || !$dbUser || !$dbPass || !$sfClientId || !$sfClientSecret || !$encKey) {
  http_response_code(500);
  echo json_encode(['error' => 'server_misconfigured']);
  error_log("[token] misconfigured env for tenant={$tenantId}");
  exit;
}

// --- Helpers for encryption (CTR with static IV derived from key hash; matches callback.php) ---
function enc_iv(string $key): string { return substr(hash('sha256', $key, true), 0, 16); }

// --- Read encrypted refresh token payload ---
try {
  $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $stmt = $pdo->prepare("SELECT data_enc FROM oauth_tokens WHERE tenant_id = ?");
  $stmt->execute([$tenantId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) {
    http_response_code(404);
    echo json_encode(['error' => 'reauthorize_required']); // no token for this tenant
    exit;
  }

  $iv = enc_iv($encKey);
  $dec = openssl_decrypt($row['data_enc'], 'aes-256-ctr', $encKey, 0, $iv);
  $payload = $dec ? json_decode($dec, true) : null;
  if (!$payload || empty($payload['refresh_token']) || empty($payload['instance_url'])) {
    http_response_code(404);
    echo json_encode(['error' => 'reauthorize_required']); // corrupted/old record
    exit;
  }
  $refreshToken = $payload['refresh_token'];
  $instanceUrl  = $payload['instance_url'];

  // --- Refresh access token from Salesforce ---
  $post = http_build_query([
    'grant_type'    => 'refresh_token',
    'client_id'     => $sfClientId,
    'client_secret' => $sfClientSecret,
    'refresh_token' => $refreshToken,
  ]);
  $ctx = stream_context_create([
    'http' => [
      'method'  => 'POST',
      'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
      'content' => $post,
      'timeout' => 25,
    ]
  ]);
  $raw = @file_get_contents('https://login.salesforce.com/services/oauth2/token', false, $ctx);
  $res = $raw ? json_decode($raw, true) : null;

  if (!$res || empty($res['access_token'])) {
    // Common causes: revoked refresh token, app policy changes, org/user revoked access
    http_response_code(401);
    echo json_encode(['error' => 'reauthorize_required']);
    error_log("[token] refresh_failed tenant={$tenantId} raw=" . substr((string)$raw, 0, 300));
    exit;
  }

  $accessToken = $res['access_token'];
  // Salesforce usually omits instance_url on refresh; use stored one if missing
  $finalInstance = $res['instance_url'] ?? $instanceUrl;
  $expiresIn = isset($res['issued_at']) ? 3600 : (int)($res['expires_in'] ?? 3600);
  $expiresAt = gmdate('c', time() + max(300, min($expiresIn, 7200))); // clamp 5m..2h just for sanity

  // (Optional) You could cache the short-lived access token in DB if you like. We return it directly.
  error_log("[token] refresh_ok tenant={$tenantId} expiresIn={$expiresIn}");

  echo json_encode([
    'access_token' => $accessToken,
    'instance_url' => $finalInstance,
    'token_type'   => 'Bearer',
    'expires_in'   => $expiresIn,
    'expires_at'   => $expiresAt
  ]);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error' => 'server_error']);
  error_log("[token] exception tenant={$tenantId} err=" . $e->getMessage());
}
