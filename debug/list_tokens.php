<?php
declare(strict_types=1);

// Minimal env+db helpers (copied style from token.php, no header/output exits)
function envv($k,$d=null){$v=getenv($k);return($v===false||$v==='')?$d:$v;}

$need=['DB_HOST','DB_NAME','DB_USER','DB_PASS'];
foreach($need as $k){ if(!envv($k)) { fwrite(STDERR,"Missing env: $k\n"); exit(2);} }

try{
  $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', envv('DB_HOST'), envv('DB_NAME'));
  $pdo = new PDO($dsn, envv('DB_USER'), envv('DB_PASS'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);

  $rows = $pdo->query("SELECT tenant_id, updated_at, LENGTH(data_enc) AS enc_len FROM oauth_tokens ORDER BY updated_at DESC")->fetchAll();
  if (!$rows) { echo "No rows in oauth_tokens\n"; exit(0); }

  echo "tenant_id | len | updated_at\n";
  echo "---------------------------------------------\n";
  foreach ($rows as $r) {
    $tid = (string)$r['tenant_id'];
    $len = (int)$r['enc_len'];
    $upd = (string)$r['updated_at'];
    $n   = strlen($tid);
    echo sprintf("%s (%d) | %d | %s\n", $tid, $n, $len, $upd);
  }
} catch (Throwable $e) {
  fwrite(STDERR, "DB ERROR: ".$e->getMessage()."\n");
  exit(1);
}
