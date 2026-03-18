<?php
declare(strict_types=1);
require __DIR__ . "/_auth.php";
header('Content-Type: application/json');

// Inputs
$tenantId      = trim((string)($_GET['tenantId']      ?? $_POST['tenantId']      ?? ''));
$provider      = strtolower(trim((string)($_GET['provider'] ?? $_POST['provider'] ?? 'salesforce')));
$userId        = trim((string)($_GET['userId']        ?? $_POST['userId']        ?? ''));
$subjectUserId = trim((string)($_GET['subjectUserId'] ?? $_POST['subjectUserId'] ?? ''));

// Resolve tenant/subject from auth_user_links if tenantId missing but userId provided
$dbHost = getenv('DB_HOST'); $dbName = getenv('DB_NAME'); $dbUser = getenv('DB_USER'); $dbPass = getenv('DB_PASS');
if ($tenantId === '' && $userId !== '') {
  $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $stmt = $pdo->prepare("
    SELECT tenant_id, subject_user_id
      FROM auth_user_links
     WHERE user_slug = ? AND provider = ? AND status = 'active'
  ");
  $stmt->execute([$userId, $provider]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row) {
    http_response_code(404);
    echo json_encode(['error' => 'unknown_user']);
    exit;
  }
  $tenantId = $row['tenant_id'];
  if ($subjectUserId === '') { $subjectUserId = $row['subject_user_id']; }
}

// Must have a tenant at this point
if ($tenantId === '') {
  http_response_code(400);
  echo json_encode(['error' => 'missing_tenantId']);
  exit;
}

// Env sanity
$encKey = getenv('TOKEN_ENC_KEY');
if (!$dbHost || !$dbName || !$dbUser || !$dbPass || !$encKey) {
  http_response_code(500);
  echo json_encode(['error' => 'server_misconfigured']);
  error_log("[token] misconfigured DB/ENC env for tenant={$tenantId}");
  exit;
}

// Provider-specific creds
$sfClientId = getenv('SF_CLIENT_ID'); $sfClientSecret = getenv('SF_CLIENT_SECRET');
$hsClientId = getenv('HS_CLIENT_ID'); $hsClientSecret = getenv('HS_CLIENT_SECRET');

// Crypto helpers
function enc_iv(string $key): string { return substr(hash('sha256', $key, true), 0, 16); }
function enc_encrypt(string $plaintext, string $key): string {
  return openssl_encrypt($plaintext, 'aes-256-ctr', $key, 0, enc_iv($key));
}
function enc_decrypt(string $cipher, string $key): ?array {
  $dec = openssl_decrypt($cipher, 'aes-256-ctr', $key, 0, enc_iv($key));
  $j = $dec ? json_decode($dec, true) : null;
  return is_array($j) ? $j : null;
}

try {
  $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

  // Load oauth_tokens row — try exact subject first, then fallback to latest for tenant
  $stmt = $pdo->prepare("
    SELECT data_enc
      FROM oauth_tokens
     WHERE provider = ? AND tenant_id = ? AND subject_user_id = ?
     ORDER BY updated_at DESC
     LIMIT 1
  ");
  $stmt->execute([$provider, $tenantId, $subjectUserId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);

  if (!$row) {
    $stmt = $pdo->prepare("
      SELECT data_enc
        FROM oauth_tokens
       WHERE provider = ? AND tenant_id = ?
       ORDER BY updated_at DESC
       LIMIT 1
    ");
    $stmt->execute([$provider, $tenantId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
  }

  if (!$row) {
    http_response_code(404);
    echo json_encode(['error' => 'reauthorize_required']); // no token stored
    exit;
  }

  // ??????  THIS IS THE CRUCIAL DECRYPT SPOT  ??????
  $payload = enc_decrypt($row['data_enc'], $encKey);
  if (!$payload) {
    http_response_code(404);
    echo json_encode(['error' => 'reauthorize_required']); // corrupted/old record
    exit;
  }

  // -----------------------------
  // HubSpot branch
  // -----------------------------
  if ($provider === 'hubspot') {
    $access     = $payload['access_token']  ?? null;
    $refresh    = $payload['refresh_token'] ?? null;
    $expiresAt  = isset($payload['expires_at']) ? (int)$payload['expires_at'] : null;
    $now        = time();
    $freshEnough = ($access && $expiresAt !== null && $expiresAt > $now + 120);

    if ($freshEnough) {
      echo json_encode([
        'access_token' => (string)$access,
        'expires_at'   => $expiresAt
      ]);
      exit;
    }

    if (!$refresh || !$hsClientId || !$hsClientSecret) {
      http_response_code(401);
      echo json_encode(['error' => 'reauthorize_required']);
      exit;
    }

    $url  = 'https://api.hubapi.com/oauth/v1/token';
    $post = http_build_query([
      'grant_type'    => 'refresh_token',
      'client_id'     => $hsClientId,
      'client_secret' => $hsClientSecret,
      'refresh_token' => $refresh,
    ], '', '&');

    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_POST           => true,
      CURLOPT_POSTFIELDS     => $post,
      CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
      CURLOPT_TIMEOUT        => 25,
    ]);
    $raw  = curl_exec($ch);
    $cerr = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($cerr) {
      http_response_code(502);
      echo json_encode(['error' => 'hubspot_refresh_curl_error', 'detail' => mb_substr($cerr, 0, 200)]);
      exit;
    }

    $res = $raw ? json_decode($raw, true) : null;
    if ($http !== 200 || !is_array($res) || empty($res['access_token'])) {
      http_response_code(401);
      echo json_encode(['error' => 'reauthorize_required', 'detail' => is_array($res) ? $res : $raw]);
      exit;
    }

    $newAccess  = (string)$res['access_token'];
    $newRefresh = isset($res['refresh_token']) && $res['refresh_token'] !== '' ? (string)$res['refresh_token'] : $refresh;
    $expires_in = isset($res['expires_in']) ? (int)$res['expires_in'] : 0;
    $newExpAt   = $expires_in > 0 ? ($now + $expires_in) : null;

    // Persist updated HS payload
    $newPayload                 = $payload;
    $newPayload['access_token'] = $newAccess;
    if ($newRefresh) $newPayload['refresh_token'] = $newRefresh;
    if ($newExpAt)   $newPayload['expires_at']    = $newExpAt;

    $enc = enc_encrypt(json_encode($newPayload, JSON_UNESCAPED_SLASHES), $encKey);
    // Try to write back to the same subject row; if we fell back, update the latest row we loaded.
    $up  = $pdo->prepare('UPDATE oauth_tokens SET data_enc = ?, updated_at = NOW() WHERE provider = ? AND tenant_id = ? ORDER BY updated_at DESC LIMIT 1');
    $up->execute([$enc, 'hubspot', $tenantId]);

    echo json_encode([
      'access_token' => $newAccess,
      'expires_at'   => $newExpAt
    ]);
    exit;
  }

  // -----------------------------
  // Salesforce branch (existing behavior)
  // -----------------------------
  if (!$sfClientId || !$sfClientSecret) {
    http_response_code(500);
    echo json_encode(['error' => 'server_misconfigured']);
    error_log("[token] SF client env missing for tenant={$tenantId}");
    exit;
  }

  if (empty($payload['refresh_token']) || empty($payload['instance_url'])) {
    http_response_code(404);
    echo json_encode(['error' => 'reauthorize_required']);
    exit;
  }

  $refreshToken = $payload['refresh_token'];
  $instanceUrl  = $payload['instance_url'];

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
    http_response_code(401);
    echo json_encode(['error' => 'reauthorize_required']);
    error_log("[token] refresh_failed tenant={$tenantId} raw=" . substr((string)$raw, 0, 300));
    exit;
  }

  $accessToken  = $res['access_token'];
  $finalInstance= $res['instance_url'] ?? $instanceUrl;
  $expiresIn    = isset($res['issued_at']) ? 3600 : (int)($res['expires_in'] ?? 3600);
  $expiresAtISO = gmdate('c', time() + max(300, min($expiresIn, 7200)));

  echo json_encode([
    'access_token' => $accessToken,
    'instance_url' => $finalInstance,
    'token_type'   => 'Bearer',
    'expires_in'   => $expiresIn,
    'expires_at'   => $expiresAtISO
  ]);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error' => 'server_error']);
  error_log("[token] exception tenant={$tenantId} err=" . $e->getMessage());
}
