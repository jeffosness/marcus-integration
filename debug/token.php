<?php
declare(strict_types=1);
header('Content-Type: application/json');

function envv($k,$d=null){$v=getenv($k);return($v===false||$v==='')?$d:$v;}
function out($code,$arr){http_response_code($code);echo json_encode($arr,JSON_UNESCAPED_SLASHES);exit;}

// Required env (use default for SF_LOGIN_URL)
$need=['SF_CLIENT_ID','SF_CLIENT_SECRET','TOKEN_SERVICE_SHARED_SECRET','DB_HOST','DB_NAME','DB_USER','DB_PASS'];
foreach($need as $k){ if(!envv($k)) out(500,['error'=>"Missing env: $k"]); }
$sfLogin = envv('SF_LOGIN_URL','https://login.salesforce.com');

// Auth (shared secret)
$secret = $_GET['secret'] ?? '';
if(!hash_equals(envv('TOKEN_SERVICE_SHARED_SECRET'),$secret)) out(401,['error'=>'unauthorized']);

// Inputs
$tenantId = $_GET['tenantId'] ?? '';
if($tenantId==='') out(400,['error'=>'tenantId required']);
$force = (($_GET['force_refresh'] ?? '')==='1');

// DB connect
try{
  $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', envv('DB_HOST'), envv('DB_NAME'));
  $pdo = new PDO($dsn, envv('DB_USER'), envv('DB_PASS'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}catch(Throwable $e){ out(500,['error'=>'db_connect_failed','detail'=>$e->getMessage()]); }

// Decrypt/Encrypt helpers (match callback.php)
function decIfNeeded(string $raw) : ?array {
  $j = json_decode($raw,true);
  if (is_array($j)) return $j;
  $k = envv('TOKEN_ENC_KEY');
  if ($k) {
    $iv  = substr(hash('sha256',$k, true), 0, 16);
    $dec = openssl_decrypt($raw,'aes-256-ctr',$k,0,$iv);
    if (is_string($dec)) {
      $j = json_decode($dec,true);
      if (is_array($j)) return $j;
    }
  }
  return null;
}
function encIfPossible(array $payload) : string {
  $j = json_encode($payload, JSON_UNESCAPED_SLASHES);
  $k = envv('TOKEN_ENC_KEY');
  if ($k) {
    $iv = substr(hash('sha256',$k, true), 0, 16);
    return openssl_encrypt($j,'aes-256-ctr',$k,0,$iv);
  }
  return $j;
}

// load/save
function loadTok(PDO $p, string $t) : ?array {
  $s=$p->prepare('SELECT data_enc FROM oauth_tokens WHERE tenant_id=:t LIMIT 1');
  $s->execute([':t'=>$t]);
  $r=$s->fetch();
  if(!$r) return null;
  return decIfNeeded((string)$r['data_enc']);
}
function saveTok(PDO $p, string $t, array $payload) : void {
  $enc = encIfPossible($payload);
  $s=$p->prepare('UPDATE oauth_tokens SET data_enc=:d WHERE tenant_id=:t');
  $s->execute([':d'=>$enc, ':t'=>$t]);
}

// expiry helpers
function expAt(array $pl){
  if(isset($pl['expires_at'])&&is_numeric($pl['expires_at'])) return (int)$pl['expires_at'];
  $issuedMs = isset($pl['issued_at'])?(int)$pl['issued_at']:null;
  $expiresIn = isset($pl['expires_in'])?(int)$pl['expires_in']:7200;
  if($issuedMs){ return (int)floor($issuedMs/1000)+$expiresIn-120; }
  return null; // force refresh if unknown
}
function isExp(?int $ts){ return !$ts || time()>=$ts; }

// refresh
function sfRefresh(array $cur, string $sfLogin){
  $cid=envv('SF_CLIENT_ID'); $cs=envv('SF_CLIENT_SECRET');
  if(empty($cur['refresh_token'])) throw new RuntimeException('missing_refresh_token');
  $url = rtrim($sfLogin,'/').'/services/oauth2/token';
  $fields = http_build_query([
    'grant_type'=>'refresh_token','client_id'=>$cid,'client_secret'=>$cs,
    'refresh_token'=>$cur['refresh_token']
  ]);
  $ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$fields,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20]);
  $resp=curl_exec($ch); if($resp===false){$e=curl_error($ch);curl_close($ch);throw new RuntimeException('curl_error: '.$e);}
  $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  $json=json_decode($resp,true); if($code!==200||!is_array($json)) throw new RuntimeException('refresh_http_'.$code.': '.$resp);

  $m=$cur;
  foreach(['access_token','instance_url','token_type','issued_at','signature','scope','id','sfdc_community_url','sfdc_community_id','sfdc_site_url','sfdc_site_id','expires_in'] as $k){
    if(array_key_exists($k,$json)) $m[$k]=$json[$k];
  }
  if(empty($m['refresh_token'])) $m['refresh_token']=$cur['refresh_token'];
  $ea=expAt($m); if($ea) $m['expires_at']=$ea;
  return $m;
}

// main
try{
  $pl = loadTok($pdo,$tenantId);
  if(!$pl) out(404,['error'=>'tenant_not_found']);

  $ea   = expAt($pl);
  $need = $force || isExp($ea) || empty($pl['access_token']) || empty($pl['instance_url']);

  if($need){
    $pl = sfRefresh($pl, $sfLogin);
    saveTok($pdo,$tenantId,$pl);
    $src = 'refreshed';
  }else{
    $src = 'stored';
  }

  $out=[
    'access_token'=>$pl['access_token']??null,
    'instance_url'=>$pl['instance_url']??null,
    'expires_at'=>$pl['expires_at']??expAt($pl),
    'source'=>$src,
  ];
  if(empty($out['access_token'])||empty($out['instance_url'])) out(500,['error'=>'token_missing_fields','detail'=>$out]);

  out(200,$out);
}catch(Throwable $e){
  out(500,['error'=>'refresh_failed','detail'=>$e->getMessage()]);
}
