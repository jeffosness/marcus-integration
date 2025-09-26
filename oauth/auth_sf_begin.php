<?php
// Auto-redirects to /start.php with a signed state.
// If you need JSON instead, call with ?mode=json (or Accept: application/json).

function b64url($s){ return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64url_json($a){ return b64url(json_encode($a, JSON_UNESCAPED_SLASHES)); }

$secret = getenv('TOKEN_SERVICE_SHARED_SECRET');
if (!$secret) { http_response_code(500); echo "Missing TOKEN_SERVICE_SHARED_SECRET"; exit; }

$userId = $_GET['userId'] ?? '';
if ($userId === '') { http_response_code(400); echo "Missing userId"; exit; }

$now = time();
$payload = [
  'userId' => $userId,
  'iat'    => $now,
  'exp'    => $now + 600, // 10 minutes
  'nonce'  => bin2hex(random_bytes(8)),
];

$payloadB64 = b64url_json($payload);
$sig = hash_hmac('sha256', $payloadB64, $secret, true);
$state = $payloadB64 . '.' . b64url($sig);

$base = rtrim((isset($_SERVER['HTTPS']) ? 'https' : 'http').'://'.$_SERVER['HTTP_HOST'], '/');
$authUrl = $base.'/start.php?state='.urlencode($state);

// If explicitly asking for JSON, return it; otherwise redirect.
$accept = $_SERVER['HTTP_ACCEPT'] ?? '';
$mode = $_GET['mode'] ?? '';
if ($mode === 'json' || stripos($accept, 'application/json') !== false) {
  header('Content-Type: application/json');
  echo json_encode(['authUrl' => $authUrl], JSON_UNESCAPED_SLASHES);
} else {
  header('Location: '.$authUrl, true, 302);
}
exit;
