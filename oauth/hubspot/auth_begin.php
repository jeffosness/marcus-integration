<?php
// oauth/hubspot/auth_begin.php — signed state; redirects to start_hs.php (JSON if Accept: application/json)

function b64url($s){ return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64url_json($a){ return b64url(json_encode($a, JSON_UNESCAPED_SLASHES)); }

$secret = getenv('TOKEN_SERVICE_SHARED_SECRET');
$public = getenv('PUBLIC_BASE_URL');
if (!$secret || !$public) { http_response_code(500); echo "Missing TOKEN_SERVICE_SHARED_SECRET or PUBLIC_BASE_URL"; exit; }

$userId = $_GET['userId'] ?? '';
if ($userId === '') { http_response_code(400); echo "Missing userId"; exit; }

$now = time();
$payload = ['provider'=>'hubspot','userId'=>$userId,'iat'=>$now,'exp'=>$now+600,'nonce'=>bin2hex(random_bytes(8))];
$payloadB64 = b64url_json($payload);
$sig = hash_hmac('sha256', $payloadB64, $secret, true);
$state = $payloadB64 . '.' . b64url($sig);

/* Use PUBLIC_BASE_URL so we never leak 127.0.0.1:8080 */
$authUrl = rtrim($public, '/') . '/start_hs.php?state=' . urlencode($state);

$accept = $_SERVER['HTTP_ACCEPT'] ?? '';
if (stripos($accept, 'application/json') !== false) {
  header('Content-Type: application/json'); echo json_encode(['authUrl'=>$authUrl]); exit;
}
header('Location: '.$authUrl, true, 302); exit;
