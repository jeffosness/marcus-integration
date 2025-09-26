<?php
// /src/internal/intent_compile.php
// Thin HTTP wrapper around /src/intent_compile.php with an auth check.
// - Over HTTP: requires POST + X-Internal-Auth header matching TOKEN_SERVICE_SHARED_SECRET
// - Over CLI: header/method checks are skipped (for local testing)

$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';

if (PHP_SAPI !== 'cli') {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo "Use POST with application/json\n";
    exit;
  }
  $hdr = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
  if (!$secret || !hash_equals($secret, $hdr)) {
    http_response_code(401);
    echo "Unauthorized\n";
    exit;
  }
}

// Delegate all logic to the compiler (single source of truth)
require __DIR__ . '/../intent_compile.php';
