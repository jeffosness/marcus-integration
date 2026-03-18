<?php
header('Content-Type: application/json');

$hdr    = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
$ip     = $_SERVER['REMOTE_ADDR'] ?? '';
$loopback = ($ip === '127.0.0.1' || $ip === '::1');

if ($secret !== '') {
  if ($hdr === $secret) {
    // Authorized via header
  } elseif ($loopback) {
    // Allow internal loopback requests from this container
  } else {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized'], JSON_UNESCAPED_SLASHES);
    exit;
  }
}
