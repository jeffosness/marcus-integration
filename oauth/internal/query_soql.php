<?php declare(strict_types=1);
require __DIR__ . "/_auth.php";
header('Content-Type: application/json');

// ---- Parse request (body first, query/form can override) ----
$body = json_decode(file_get_contents('php://input'), true) ?: [];

$provider = strtolower(trim((string)(
  $_GET['provider'] ?? $_POST['provider'] ?? ($body['provider'] ?? 'salesforce')
)));

$userId = trim((string)(
  $_GET['userId'] ?? $_POST['userId'] ??
  $_GET['user']   ?? $_POST['user']   ??
  ($body['user'] ?? $body['userId'] ?? '')
));

$tenantId = trim((string)(
  $_GET['tenantId'] ?? $_POST['tenantId'] ?? ($body['tenantId'] ?? '')
));

$subjectUserId = trim((string)(
  $_GET['subjectUserId'] ?? $_POST['subjectUserId'] ?? ($body['subjectUserId'] ?? '')
));

$soql = trim((string)(
  $_GET['soql'] ?? $_POST['soql'] ?? ($body['soql'] ?? '')
));

if ($provider !== 'salesforce') {
  http_response_code(500);
  echo json_encode(['error' => "Unsupported provider: $provider", 'type' => 'InvalidArgumentException']);
  exit;
}
if ($soql === '') {
  http_response_code(500);
  echo json_encode(['error' => "Missing 'soql'", 'type' => 'InvalidArgumentException']);
  exit;
}

// ---- Resolve tenantId from auth_user_links if only userId provided ----
try {
  if ($tenantId === '' && $userId !== '') {
    $dbHost = getenv('DB_HOST'); $dbName = getenv('DB_NAME'); $dbUser = getenv('DB_USER'); $dbPass = getenv('DB_PASS');
    $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $stmt = $pdo->prepare("SELECT tenant_id, subject_user_id FROM auth_user_links WHERE user_slug=? AND provider=? AND status='active'");
    $stmt->execute([$userId, $provider]);
    if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
      $tenantId = $row['tenant_id'];
      if ($subjectUserId === '') { $subjectUserId = $row['subject_user_id']; }
    }
  }
} catch (\Throwable $e) {
  // carry on; if unresolved, token service may still handle tenantId-less calls via userId
}

// default subjectUserId if still empty
if ($subjectUserId === '') { $subjectUserId = 'INTEGRATION'; }

// ---- Call the internal token service ----
$tokenBase = getenv('TOKEN_SERVICE_URL') ?: 'http://localhost/internal/token.php';
$qs = http_build_query([
  'provider'       => $provider,
  'userId'         => $userId,
  'tenantId'       => $tenantId,
  'subjectUserId'  => $subjectUserId,
], '', '&');

$tokenUrl = (strpos($tokenBase, '?') === false) ? ($tokenBase . '?' . $qs) : ($tokenBase . '&' . $qs);

$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
$ch = curl_init($tokenUrl);
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HTTPHEADER => [
    'X-Internal-Auth: ' . $secret,
    'Accept: application/json',
  ],
]);
$tokenResp = curl_exec($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

if ($tokenResp === false || $http !== 200) {
  http_response_code(500);
  $desc = $tokenResp ?: $err;
  echo json_encode(['error' => "token_service_error_http_$http: $desc", 'type' => 'RuntimeException']);
  exit;
}

$tok = json_decode($tokenResp, true);
$access = $tok['access_token'] ?? '';
$instance = $tok['instance_url'] ?? '';
if (!$access || !$instance) {
  http_response_code(500);
  echo json_encode(['error' => 'token_service_bad_payload', 'type' => 'RuntimeException']);
  exit;
}

// ---- Run the SOQL ----
$apiVersion = 'v58.0';
$queryUrl = rtrim($instance, '/') . "/services/data/$apiVersion/query?q=" . rawurlencode($soql);

$ch = curl_init($queryUrl);
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HTTPHEADER => [
    'Authorization: Bearer ' . $access,
    'Accept: application/json',
  ],
]);
$sfResp = curl_exec($ch);
$sfHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$sfErr  = curl_error($ch);
curl_close($ch);

if ($sfResp === false) {
  http_response_code(500);
  echo json_encode(['error' => "salesforce_curl_error: $sfErr", 'type' => 'RuntimeException']);
  exit;
}

// Pass through Salesforce status code & body
http_response_code($sfHttp ?: 200);
echo $sfResp;
