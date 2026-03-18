<?php declare(strict_types=1);
require __DIR__ . "/_auth.php";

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

// ---- Parse request (body first, then allow query/form to override) ----
$body = json_decode(file_get_contents('php://input'), true) ?: [];

$provider = strtolower(trim((string)(
  $_GET['provider'] ?? $_POST['provider'] ?? ($body['provider'] ?? 'salesforce')
)));

$user = trim((string)(
  $_GET['userId'] ?? $_POST['userId'] ??
  $_GET['user']   ?? $_POST['user']   ??
  ($body['user'] ?? $body['userId'] ?? '')
));

$api = (
  $_GET['apiVersion'] ?? $_POST['apiVersion'] ??
  ($body['apiVersion'] ?? null)
);

$object = trim((string)(
  $_GET['object'] ?? $_POST['object'] ??
  ($body['object'] ?? $body['sobject'] ?? '')
));

header('Content-Type: application/json');

// ---- Resolve tenantId from userId (auth_user_links) and export for legacy code ----
$tenantId = trim((string)($_GET['tenantId'] ?? $_POST['tenantId'] ?? ''));
if ($tenantId === '' && $user !== '') {
  $dbHost = getenv('DB_HOST'); $dbName = getenv('DB_NAME'); $dbUser = getenv('DB_USER'); $dbPass = getenv('DB_PASS');
  try {
    $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $stmt = $pdo->prepare("SELECT tenant_id FROM auth_user_links WHERE user_slug=? AND provider=? AND status='active'");
    $stmt->execute([$user, $provider]);
    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
      $tenantId = $row['tenant_id'];
      $_GET['tenantId'] = $_POST['tenantId'] = $tenantId;
    }
  } catch (\Throwable $e) {
    // fall through; DescribeService / SalesforceClient may still error if it needs tenant
  }
}
if ($tenantId !== '') {
  // Export for any legacy readers (your error text explicitly referenced this key)
  putenv("TENANT_SF_ORG_ID={$tenantId}");
}

try {
  if ($provider !== 'salesforce') {
    throw new InvalidArgumentException("Unsupported provider: $provider");
  }
  if ($object === '') {
    throw new InvalidArgumentException("Missing 'object'");
  }

  // NOTE: SalesforceClient still receives the user slug; it can call the token endpoint
  // using userId (we already use that flow in token.php).
  $svc = new DescribeService(new SalesforceClient($user, $api));
  $out = $svc->handle($object);

  echo json_encode($out, JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
  http_response_code(500);
  echo json_encode(['error' => $e->getMessage(), 'type' => get_class($e)], JSON_UNESCAPED_SLASHES);
}
