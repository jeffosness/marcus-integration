<?php
require __DIR__ . "/_auth.php";   // so it still requires the internal header
header("Content-Type: application/json");

$tenantId     = trim((string)($_GET['tenantId'] ?? $_POST['tenantId'] ?? ''));
$provider     = strtolower(trim((string)($_GET['provider'] ?? $_POST['provider'] ?? 'salesforce')));
$userId       = trim((string)($_GET['userId'] ?? $_POST['userId'] ?? ''));
$subjectUserId= trim((string)($_GET['subjectUserId'] ?? $_POST['subjectUserId'] ?? ''));

$dbHost = getenv('DB_HOST'); $dbName = getenv('DB_NAME'); $dbUser = getenv('DB_USER'); $dbPass = getenv('DB_PASS');
$out = ['inputs'=>compact('tenantId','provider','userId','subjectUserId'), 'env'=>compact('dbHost','dbName','dbUser')];

if ($tenantId === '' && $userId !== '') {
  try {
    $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $stmt = $pdo->prepare("SELECT tenant_id, subject_user_id, status FROM auth_user_links WHERE user_slug=? AND provider=?");
    $stmt->execute([$userId,$provider]);
    $out['link_row'] = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
  } catch (Throwable $e) {
    $out['error'] = ['type'=>get_class($e), 'msg'=>$e->getMessage()];
  }
}

echo json_encode($out, JSON_PRETTY_PRINT);
