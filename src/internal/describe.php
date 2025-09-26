<?php
// /src/internal/describe.php
// Returns provider object metadata (fields, types, filterability) for the user's connected org.
// POST JSON (HTTP) or STDIN (CLI):
// { "provider":"salesforce", "userId":"<marcus user id>", "object":"account", "apiVersion":"v59.0" }
//
// Security (HTTP): X-Internal-Auth must match TOKEN_SERVICE_SHARED_SECRET.

function json_error($code, $msg) {
  if (PHP_SAPI !== 'cli') http_response_code($code);
  echo is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_SLASHES);
  if (PHP_SAPI === 'cli') echo "\n";
  exit;
}
function arr_get($a,$k,$d=null){ return array_key_exists($k,$a)?$a[$k]:$d; }

// Simple GET wrapper
function http_get($url, $headers = [], $timeout = 30) {
  $ctx = stream_context_create([
    'http' => [
      'method' => 'GET',
      'header' => implode("\r\n", $headers),
      'ignore_errors' => true,
      'timeout' => $timeout
    ]
  ]);
  $body = @file_get_contents($url, false, $ctx);
  $status = 0;
  if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) {
    $status = (int)$m[1];
  }
  return [$status, $body ?: '', $http_response_header ?? []];
}

// ----- Auth (HTTP) -----
$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
if (PHP_SAPI !== 'cli') {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405); header('Allow: POST'); echo "Use POST with application/json\n"; exit;
  }
  $hdr = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
  if (!$secret || !hash_equals($secret, $hdr)) json_error(401, 'unauthorized');
}

// ----- Read request -----
$raw = (PHP_SAPI === 'cli') ? stream_get_contents(STDIN) : file_get_contents('php://input');
$req = json_decode((string)$raw, true);
if (!is_array($req)) json_error(400, 'invalid_json');

$provider = $req['provider'] ?? 'salesforce';
$userId   = $req['userId']   ?? '';
$object   = $req['object']   ?? '';
$api      = $req['apiVersion'] ?? 'v59.0';
if ($provider !== 'salesforce') json_error(400, 'only_salesforce_supported');
if ($userId === '' || $object === '') json_error(400, 'userId_and_object_required');

// ----- Resolve tenantId via status endpoint -----
$statusUrl = "http://127.0.0.1/auth_sf_status.php?provider=" . rawurlencode($provider) . "&userId=" . rawurlencode($userId);
$STATUS_JSON = @file_get_contents($statusUrl);
if ($STATUS_JSON === false) json_error(502, 'status_unreachable');
$STATUS = json_decode($STATUS_JSON, true);
if (!is_array($STATUS) || empty($STATUS['tenantId'])) json_error(404, ['error'=>'tenant_not_found_for_user','userId'=>$userId]);
$tenantId = $STATUS['tenantId'];

// ----- Token service (shared-secret in query string) -----
$tokenUrl = "http://127.0.0.1/internal/token.php?provider=" . rawurlencode($provider)
          . "&tenantId=" . rawurlencode($tenantId)
          . "&secret=" . rawurlencode($secret);
list($tsStatus, $tsBody) = http_get($tokenUrl, ['Accept: application/json']);
$tsJson = json_decode($tsBody, true);
if ($tsStatus !== 200 || !is_array($tsJson)) json_error(502, ['error'=>'token_service_error','status'=>$tsStatus,'body'=>$tsBody]);

$accessToken = $tsJson['access_token'] ?? ($tsJson['token']['access_token'] ?? null);
$instanceUrl = $tsJson['instance_url'] ?? ($tsJson['token']['instance_url'] ?? null);
if (!$accessToken || !$instanceUrl) json_error(502, 'token_missing_fields');

// ----- Cache (per provider-tenant-object) -----
$cacheDir = '/tmp/describe_cache';
@mkdir($cacheDir, 0777, true);
$key = $provider . '__' . $tenantId . '__' . strtolower($object);
$cacheFile = $cacheDir . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $key) . '.json';
$TTL = 3600; // 1 hour

if (is_file($cacheFile) && (time() - filemtime($cacheFile) < $TTL)) {
  $cached = @file_get_contents($cacheFile);
  if ($cached !== false) {
    if (PHP_SAPI === 'cli') { echo $cached . "\n"; } else { header('Content-Type: application/json'); echo $cached; }
    exit;
  }
}

// ----- Salesforce describe -----
$descUrl = rtrim($instanceUrl, '/') . "/services/data/$api/sobjects/" . rawurlencode(ucfirst($object)) . "/describe";
list($sfStatus, $sfBody) = http_get($descUrl, [
  "Authorization: Bearer $accessToken",
  'Accept: application/json'
]);
if ($sfStatus !== 200) json_error(502, ['error'=>'salesforce_error','status'=>$sfStatus,'body'=>$sfBody]);
$desc = json_decode($sfBody, true);
if (!is_array($desc)) json_error(502, 'bad_describe_json');

// ----- Slim projection (useful for compiler validation) -----
$fields = [];
foreach ($desc['fields'] ?? [] as $f) {
  $fields[] = [
    'name'        => $f['name'] ?? '',
    'label'       => $f['label'] ?? '',
    'type'        => $f['type'] ?? '',
    'length'      => $f['length'] ?? null,
    'nillable'    => $f['nillable'] ?? null,
    'updateable'  => $f['updateable'] ?? null,
    'createable'  => $f['createable'] ?? null,
    'filterable'  => $f['filterable'] ?? null,
    'sortable'    => $f['sortable'] ?? null,
    'calculated'  => $f['calculated'] ?? null
  ];
}

$out = json_encode([
  'provider'  => $provider,
  'userId'    => $userId,
  'tenantId'  => $tenantId,
  'object'    => strtolower($object),
  'count'     => count($fields),
  'fields'    => $fields
], JSON_UNESCAPED_SLASHES);

// Cache and respond
@file_put_contents($cacheFile, $out);
if (PHP_SAPI === 'cli') { echo $out . "\n"; } else { header('Content-Type: application/json'); echo $out; }
