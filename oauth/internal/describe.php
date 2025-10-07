<?php declare(strict_types=1);

// ---- Auth ----
$hdr = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
if ($secret && $hdr !== $secret) {
  http_response_code(401);
  header('Content-Type: application/json');
  echo json_encode(['error' => 'unauthorized'], JSON_UNESCAPED_SLASHES);
  exit;
}

// ---- Load services ----
require_once '/app/src/Services/SalesforceClient.php';
require_once '/app/src/Services/DescribeService.php';

use App\Services\{SalesforceClient, DescribeService};

// ---- Parse request ----
$body     = json_decode(file_get_contents('php://input'), true) ?: [];
$provider = $body['provider'] ?? 'salesforce';
$user     = $body['user'] ?? ($body['userId'] ?? '');
$api      = $body['apiVersion'] ?? null;
$object   = $body['object'] ?? ($body['sobject'] ?? '');

try {
  if ($provider !== 'salesforce') throw new InvalidArgumentException("Unsupported provider: $provider");
  if (!$object) throw new InvalidArgumentException("Missing 'object'");

  $svc = new DescribeService(new SalesforceClient($user, $api));
  $out = $svc->handle($object);

  header('Content-Type: application/json');
  echo json_encode($out, JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
  http_response_code(500);
  header('Content-Type: application/json');
  echo json_encode(['error' => $e->getMessage(), 'type' => get_class($e)], JSON_UNESCAPED_SLASHES);
}
