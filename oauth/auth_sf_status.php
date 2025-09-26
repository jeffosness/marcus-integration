<?php
header('Content-Type: application/json');

$userId = $_GET['userId'] ?? '';
if ($userId === '') { http_response_code(400); echo json_encode(['error'=>'Missing userId']); exit; }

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

  if ($row && !empty($row['tenant_id'])) {
    echo json_encode(['connected' => true, 'tenantId' => $row['tenant_id']]);
  } else {
    echo json_encode(['connected' => false]);
  }
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error' => 'DB error']);
}
