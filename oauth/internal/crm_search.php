<?php
// /oauth/internal/crm_search.php
// HTTP shim: forwards the request body to the CLI orchestrator (/app/src/internal/crm_search.php).
// Security: requires X-Internal-Auth header == TOKEN_SERVICE_SHARED_SECRET.

declare(strict_types=1);
header('Content-Type: application/json');

function fail(int $code, $msg) {
  http_response_code($code);
  echo is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_SLASHES);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Allow: POST');
  fail(405, 'Use POST with application/json');
}

$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
$hdr    = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
if (!$secret || !hash_equals($secret, $hdr)) {
  fail(401, ['error' => 'unauthorized']);
}

$raw = file_get_contents('php://input') ?: '';

// Run the CLI orchestrator with the raw JSON on stdin
$cmd = 'php /app/src/internal/crm_search.php';
$desc = [
  0 => ['pipe','r'],
  1 => ['pipe','w'],
  2 => ['pipe','w'],
];
$proc = proc_open($cmd, $desc, $pipes);
if (!is_resource($proc)) fail(502, ['error' => 'proc_open_failed']);

fwrite($pipes[0], $raw); fclose($pipes[0]);
$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
$err = stream_get_contents($pipes[2]); fclose($pipes[2]);
$code = proc_close($proc);

if ($code !== 0) {
  // Pass through stdout if present (it may already be JSON), otherwise return stderr
  http_response_code(502);
  echo $out !== '' ? $out : json_encode(['error' => 'executor_failed', 'stderr' => $err], JSON_UNESCAPED_SLASHES);
  exit;
}

echo $out;
