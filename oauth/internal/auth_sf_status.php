<?php declare(strict_types=1);
require __DIR__ . "/_auth.php";  // enforces X-Internal-Auth

header('Content-Type: application/json');

$provider = strtolower(trim((string)($_GET['provider'] ?? $_POST['provider'] ?? 'salesforce')));
$userId   = trim((string)($_GET['userId']   ?? $_POST['userId']   ?? ''));

if ($userId === '') {
  http_response_code(400);
  echo json_encode(['error' => 'missing_userId']);
  exit;
}

$dbHost = getenv('DB_HOST'); $dbName = getenv('DB_NAME'); $dbUser = getenv('DB_USER'); $dbPass = getenv('DB_PASS');

try {
  $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

  // Find the link row for this AI user
  $stmt = $pdo->prepare("SELECT tenant_id, subject_user_id, status
                           FROM auth_user_links
                          WHERE user_slug = ? AND provider = ? AND status = 'active'");
  $stmt->execute([$userId, $provider]);
  $link = $stmt->fetch(PDO::FETCH_ASSOC);

  if (!$link) {
    http_response_code(404);
    echo json_encode(['error' => 'unknown_user']);
    exit;
  }

  $tenantId      = (string)$link['tenant_id'];
  $subjectUserId = (string)($link['subject_user_id'] ?: 'INTEGRATION');

  // Do we have a token for this (provider, tenant, subject)?
  $stmt = $pdo->prepare("SELECT 1 FROM oauth_tokens WHERE provider=? AND tenant_id=? AND subject_user_id=?");
  $stmt->execute([$provider, $tenantId, $subjectUserId]);
  $hasToken = (bool)$stmt->fetchColumn();

  echo json_encode([
    'provider'   => $provider,
    'userId'     => $userId,
    'tenantId'   => $tenantId,
    'subject'    => $subjectUserId,
    'connected'  => $hasToken,
    'status'     => $hasToken ? 'active' : 'reauthorize_required'
  ], JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
  http_response_code(500);
  echo json_encode(['error'=>'server_error','detail'=>$e->getMessage()]);
}
