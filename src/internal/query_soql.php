<?php
// /src/internal/query_soql.php
// Execute a SOQL query against Salesforce using the token service.
// POST JSON body (HTTP) or STDIN (CLI):
// { "provider":"salesforce", "tenantId":"<tenant_id>", "soql":"SELECT ...", "apiVersion":"v59.0" }
// - provider defaults to "salesforce"
// - apiVersion optional, defaults v59.0
//
// Security: Over HTTP, require X-Internal-Auth header matching TOKEN_SERVICE_SHARED_SECRET.

function json_error($code, $msg) {
  if (PHP_SAPI !== 'cli') http_response_code($code);
  echo (PHP_SAPI === 'cli') ? "$msg\n" : $msg;
  exit;
}

$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';

if (PHP_SAPI !== 'cli') {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405); header('Allow: POST'); echo "Use POST with application/json\n"; exit;
  }
  $hdr = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
  if (!$secret || !hash_equals($secret, $hdr)) { json_error(401, "Unauthorized\n"); }
}

// Read body (HTTP) or STDIN (CLI)
$raw = (PHP_SAPI === 'cli') ? stream_get_contents(STDIN) : file_get_contents('php://input');
$req = json_decode((string)$raw, true);
if (!is_array($req)) json_error(400, "Invalid JSON\n");

// Inputs
$provider  = $req['provider']  ?? 'salesforce';
$tenantId  = $req['tenantId']  ?? '';
$soql      = $req['soql']      ?? '';
$api       = $req['apiVersion']?? 'v59.0';
if ($provider !== 'salesforce') json_error(400, "Only provider=salesforce supported in this endpoint\n");
if ($tenantId === '') json_error(400, "Missing tenantId\n");
if ($soql === '') json_error(400, "Missing soql\n");

// Helper: HTTP GET
function http_get($url, $headers = []) {
  $ctx = stream_context_create([
    'http' => [
      'method' => 'GET',
      'header' => implode("\r\n", $headers),
      'ignore_errors' => true,
      'timeout' => 30
    ]
  ]);
  $body = @file_get_contents($url, false, $ctx);
  $status = 0;
  if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
    $status = (int)$m[1];
  }
  return [$status, $body ?: '', $http_response_header ?? []];
}

// 1) Get a fresh access token from the internal token service
$tokenUrl = "http://127.0.0.1/internal/token.php?provider=" . rawurlencode($provider)
          . "&tenantId=" . rawurlencode($tenantId)
          . "&secret=" . rawurlencode($secret);
list($tsStatus, $tsBody) = http_get($tokenUrl, [
  'Accept: application/json',
  'X-Internal-Auth: ' . $secret
]);

$tsJson = json_decode($tsBody, true);
if ($tsStatus !== 200 || !is_array($tsJson)) {
  json_error(502, "Token service error ($tsStatus): $tsBody\n");
}

// Try common token shapes
$accessToken = $tsJson['access_token'] ?? ($tsJson['token']['access_token'] ?? null);
$instanceUrl = $tsJson['instance_url'] ?? ($tsJson['token']['instance_url'] ?? null);
if (!$accessToken || !$instanceUrl) {
  json_error(502, "Token payload missing access_token/instance_url\n");
}

// 2) Call Salesforce Query API
$qUrl = rtrim($instanceUrl, '/') . "/services/data/$api/query?q=" . rawurlencode($soql);
list($sfStatus, $sfBody, $sfHdr) = http_get($qUrl, [
  "Authorization: Bearer $accessToken",
  'Accept: application/json'
]);

// 3) Respond
if (PHP_SAPI === 'cli') {
  echo $sfBody . "\n";
} else {
  header('Content-Type: application/json');
  if ($sfStatus >= 200 && $sfStatus < 300) {
    echo $sfBody;
  } else {
    http_response_code(502);
    echo json_encode(['error' => 'salesforce_error', 'status' => $sfStatus, 'body' => $sfBody], JSON_UNESCAPED_SLASHES);
  }
}
