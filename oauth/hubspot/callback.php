<?php
declare(strict_types=1);

function http400($m){ http_response_code(400); echo $m; exit; }
function http500($m){ http_response_code(500); echo $m; exit; }
function b64url_decode_safe(string $s): string { $r=strlen($s)%4; if($r)$s.=str_repeat('=',4-$r); return base64_decode(strtr($s,'-_','+/')); }

$code = $_GET['code'] ?? ''; $stateRaw = $_GET['state'] ?? '';
if ($code==='') http400('Missing code');

$clientId = getenv('HS_CLIENT_ID'); $clientSecret = getenv('HS_CLIENT_SECRET'); $public = getenv('PUBLIC_BASE_URL');
if(!$clientId||!$clientSecret||!$public) http500('Missing HS_CLIENT_ID/HS_CLIENT_SECRET/PUBLIC_BASE_URL');
$redirect = rtrim($public,'/').'/callback_hs.php';

// Token exchange
$ch = curl_init('https://api.hubapi.com/oauth/v1/token');
curl_setopt_array($ch, [
  CURLOPT_RETURNTRANSFER=>true,
  CURLOPT_POST=>true,
  CURLOPT_POSTFIELDS=>http_build_query([
    'grant_type'=>'authorization_code',
    'client_id'=>$clientId, 'client_secret'=>$clientSecret,
    'redirect_uri'=>$redirect, 'code'=>$code,
  ]),
  CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],
  CURLOPT_TIMEOUT=>15,
]);
$body = curl_exec($ch); $http=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
if ($http!==200) http500('Token exchange failed: '.$http.' '.$body);
$t = json_decode($body,true); if(!is_array($t)) http500('Token not JSON');

// Identify tenant & subject
$access = $t['access_token'] ?? null; $refresh = $t['refresh_token'] ?? null;
if(!$access) http500('Missing access_token from HubSpot');
$tenantId = (string)($t['hub_id'] ?? $t['portal_id'] ?? ''); // HubSpot account id
if($tenantId==='') http500('Missing hub_id/portal_id');

$subject = 'INTEGRATION';
// HubSpot user info (email address)
$ch = curl_init('https://api.hubapi.com/oauth/v1/access-tokens/'.$access);
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>10]);
$uBody = curl_exec($ch); $uHttp = curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
if($uHttp===200){
  $ui = json_decode($uBody, true);
  if (!empty($ui['user'])) $subject = $ui['user'];
}
# normalize and cap to 190 to match DB
$subject = mb_strtolower(trim((string)$subject));
$subject = mb_substr($subject, 0, 190);
if ($subject === '') $subject = 'integration';


// Encrypt & save tokens
$key=getenv('TOKEN_ENC_KEY'); if(!$key) http500('Missing TOKEN_ENC_KEY');
$payload=json_encode(['access_token'=>$access,'refresh_token'=>$refresh,'saved_at'=>time()], JSON_UNESCAPED_SLASHES);
$iv=substr(hash('sha256',$key,true),0,16); $dataEnc=openssl_encrypt($payload,'aes-256-ctr',$key,0,$iv);

$dbHost=getenv('DB_HOST')?:'db'; $dbName=getenv('DB_NAME')?:'pb'; $dbUser=getenv('DB_USER')?:'pb'; $dbPass=getenv('DB_PASS')?:'pbpass';
try{
  $pdo=new PDO("mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4",$dbUser,$dbPass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $stmt=$pdo->prepare("REPLACE INTO oauth_tokens (provider,tenant_id,subject_user_id,data_enc) VALUES ('hubspot',?,?,?)");
  $stmt->execute([$tenantId,$subject,$dataEnc]);
}catch(Throwable $e){ http500('DB save error: '.$e->getMessage()); }

// Bind MCP user slug -> HS tenant & subject
$secret=getenv('TOKEN_SERVICE_SHARED_SECRET'); $userId=null;
if($secret && $stateRaw && strpos($stateRaw,'.')!==false){
  [$p64,$s64]=explode('.',$stateRaw,2);
  if(hash_equals(hash_hmac('sha256',$p64,$secret,true), b64url_decode_safe($s64))){
    $pl=json_decode(b64url_decode_safe($p64),true);
    if($pl && ($pl['provider']??'')==='hubspot' && !empty($pl['userId']) && time()<=(int)$pl['exp']) $userId=trim((string)$pl['userId']);
  }
}
if($userId){
  try{
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_user_links (
      provider VARCHAR(64) NOT NULL,
      user_slug VARCHAR(190) NOT NULL,
      tenant_id VARCHAR(64) NOT NULL,
      subject_user_id VARCHAR(190) NOT NULL,
      status VARCHAR(32) NOT NULL DEFAULT 'active',
      updated_at DATETIME NOT NULL,
      PRIMARY KEY (provider,user_slug),
      KEY provider (provider,tenant_id,subject_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $up=$pdo->prepare("INSERT INTO auth_user_links(provider,user_slug,tenant_id,subject_user_id,status,updated_at)
      VALUES('hubspot',?,?,?,?,NOW())
      ON DUPLICATE KEY UPDATE tenant_id=VALUES(tenant_id), subject_user_id=VALUES(subject_user_id), status='active', updated_at=NOW()");
    $up->execute([$userId,$tenantId,$subject]);
  }catch(Throwable $e){ error_log('auth_user_links upsert failed: '.$e->getMessage()); }
}

echo "HubSpot connected! You can close this window.";
