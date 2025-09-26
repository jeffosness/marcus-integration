<?php
header('Content-Type: application/json');

/**
 * GET /contacts_search.php?userId=...&search=optional
 */

$userId = $_GET['userId'] ?? '';
$search = trim($_GET['search'] ?? '');

if ($userId === '') {
  http_response_code(400);
  echo json_encode(['error' => 'Missing userId']);
  exit;
}

/* === DB: userId -> tenant_id === */
$dbHost = getenv('DB_HOST') ?: 'db';
$dbName = getenv('DB_NAME') ?: 'pb';
$dbUser = getenv('DB_USER') ?: 'pb';
$dbPass = getenv('DB_PASS') ?: 'pbpass';

try {
  $pdo = new PDO("mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4", $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
  ]);
  $stmt = $pdo->prepare('SELECT tenant_id FROM tenant_bindings WHERE user_id = ? LIMIT 1');
  $stmt->execute([$userId]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$row || empty($row['tenant_id'])) {
    http_response_code(404);
    echo json_encode(['error' => 'User not connected']);
    exit;
  }
  $tenantId = $row['tenant_id'];
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error' => 'DB error']);
  exit;
}

/* === Token service === */
$secret = getenv('TOKEN_SERVICE_SHARED_SECRET');
if (!$secret) {
  http_response_code(500);
  echo json_encode(['error' => 'Missing TOKEN_SERVICE_SHARED_SECRET']);
  exit;
}
$tokUrl  = 'http://127.0.0.1/internal/token.php?tenantId=' . urlencode($tenantId) . '&secret=' . urlencode($secret);
$tokJson = @file_get_contents($tokUrl);
if (!$tokJson) { http_response_code(502); echo json_encode(['error' => 'Token service unavailable']); exit; }
$tok = json_decode($tokJson, true);
$access  = $tok['access_token'] ?? null;
$instance= $tok['instance_url'] ?? null;
if (!$access || !$instance) {
  http_response_code(500);
  echo json_encode(['error' => 'Token service response invalid']);
  exit;
}

/* === Build SOQL === */
if ($search === '') {
  $soql = "SELECT Id, FirstName, LastName, Email, Phone, Account.Name FROM Contact ORDER BY LastModifiedDate DESC LIMIT 25";
} else {
  $term    = preg_replace('/[^a-zA-Z0-9 @._\\-+]/', ' ', $search);
  $term    = trim($term);
  $termEsc = str_replace("'", "''", $term);
  $where = "(FirstName LIKE '%$termEsc%' OR LastName LIKE '%$termEsc%' OR Email LIKE '%$termEsc%' OR Phone LIKE '%$termEsc%' OR Account.Name LIKE '%$termEsc%')";
  $soql = "SELECT Id, FirstName, LastName, Email, Phone, Account.Name FROM Contact WHERE $where ORDER BY LastModifiedDate DESC LIMIT 50";
}

/* === Salesforce query === */
$apiUrl = rtrim($instance, '/') . '/services/data/v57.0/query?q=' . urlencode($soql);
$ch = curl_init($apiUrl);
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $access, 'Accept: application/json'],
  CURLOPT_TIMEOUT => 15
]);
$body = curl_exec($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http !== 200 || !$body) {
  http_response_code(502);
  echo json_encode(['error' => 'Salesforce query failed', 'status' => $http, 'body' => $body]);
  exit;
}

$j = json_decode($body, true);
$records = $j['records'] ?? [];

$out = [];
foreach ($records as $r) {
  $out[] = [
    'id'          => $r['Id'] ?? null,
    'firstName'   => $r['FirstName'] ?? null,
    'lastName'    => $r['LastName'] ?? null,
    'email'       => $r['Email'] ?? null,
    'phone'       => $r['Phone'] ?? null,
    'accountName' => isset($r['Account']['Name']) ? $r['Account']['Name'] : null,
  ];
}

echo json_encode([
  'total'   => $j['totalSize'] ?? count($out),
  'done'    => $j['done'] ?? null,
  'records' => $out
]);
