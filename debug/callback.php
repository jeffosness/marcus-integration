<?php
header('Content-Type: text/html; charset=utf-8');

$code  = $_GET['code']  ?? '';
$state = $_GET['state'] ?? ''; // tenantId
$loginUrl     = getenv('SF_LOGIN_URL') ?: 'https://login.salesforce.com';
$clientId     = getenv('SF_CLIENT_ID');
$clientSecret = getenv('SF_CLIENT_SECRET');
$redirectUri  = 'https://oauth.phoneburner.biz/callback.php';

$missing=[];
foreach (['code'=>$code,'tenantId'=>$state,'SF_CLIENT_ID'=>$clientId,'SF_CLIENT_SECRET'=>$clientSecret] as $k=>$v){
  if(!$v){$missing[]=$k;}
}
if ($missing){ http_response_code(500); echo "<h1>Config missing</h1><pre>".htmlspecialchars(implode(', ',$missing))."</pre>"; exit; }

# 1) Exchange authorization code → tokens
$tokenUrl = rtrim($loginUrl,'/').'/services/oauth2/token';
$post = http_build_query([
  'grant_type'=>'authorization_code',
  'code'=>$code,
  'client_id'=>$clientId,
  'client_secret'=>$clientSecret,
  'redirect_uri'=>$redirectUri,
],'','&');

$ch=curl_init($tokenUrl);
curl_setopt_array($ch,[
  CURLOPT_POST=>true,
  CURLOPT_POSTFIELDS=>$post,
  CURLOPT_RETURNTRANSFER=>true,
  CURLOPT_HEADER=>false,
  CURLOPT_TIMEOUT=>20,
]);
$body=curl_exec($ch);
$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);
$err=curl_errno($ch); $errstr=curl_error($ch);
curl_close($ch);

echo "<h1>OAuth Callback (debug PDO)</h1>";
echo "<p>HTTP=$http curl=$err $errstr</p>";

$json=json_decode($body,true);

# 2) Store RAW JSON in oauth_tokens.data_enc using PDO (no encryption yet)
$dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), getenv('DB_NAME'));
$user = getenv('DB_USER'); $pass = getenv('DB_PASS');

try {
  $pdo = new PDO($dsn, $user, $pass, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ]);
  $pdo->exec("CREATE TABLE IF NOT EXISTS oauth_tokens (
      tenant_id VARCHAR(64) PRIMARY KEY,
      data_enc  TEXT NOT NULL,
      updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
  )");

  $stmt = $pdo->prepare("
    INSERT INTO oauth_tokens (tenant_id, data_enc, updated_at)
    VALUES (:t, :d, NOW())
    ON DUPLICATE KEY UPDATE data_enc=VALUES(data_enc), updated_at=VALUES(updated_at)
  ");
  $stmt->execute([':t'=>$state, ':d'=>$body ?: '']);
  $row = $pdo->query("SELECT LENGTH(data_enc) AS enc_len, updated_at FROM oauth_tokens WHERE tenant_id=".$pdo->quote($state))->fetch(PDO::FETCH_ASSOC);
  echo "<p style='color:green'>Saved raw JSON for tenant ".htmlspecialchars($state)."</p>";
  echo "<pre>enc_len={$row['enc_len']} updated_at={$row['updated_at']}</pre>";
} catch (Throwable $e) {
  echo "<p style='color:red'>DB error: ".htmlspecialchars($e->getMessage())."</p>";
}

# 3) Show parsed bits for visibility
if(!empty($json['instance_url'])){
  echo "<p><b>Instance URL:</b> ".htmlspecialchars($json['instance_url'])."</p>";
}
if(!empty($json['access_token'])){
  echo "<p><b>Access Token</b><br><textarea style='width:100%;height:70px'>".htmlspecialchars($json['access_token'])."</textarea></p>";
}
if(!empty($json['refresh_token'])){
  echo "<p><b>Refresh Token</b><br><textarea style='width:100%;height:70px'>".htmlspecialchars($json['refresh_token'])."</textarea></p>";
}
