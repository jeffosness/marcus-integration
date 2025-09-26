<?php
// /src/internal/crm_search.php
// Orchestrates: resolve tenant -> get describe -> compile intent -> execute SOQL.
// Input (HTTP POST or STDIN):
// { "provider":"salesforce", "userId":"...", "intent":{ ... } }

declare(strict_types=1);

function jerr(int $code, $msg){
  if (PHP_SAPI !== 'cli') http_response_code($code);
  echo is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_SLASHES);
  if (PHP_SAPI === 'cli') echo "\n";
  exit;
}
function http_post_local($path, $json, $headerAuth){
  $ctx = stream_context_create([
    'http' => [
      'method'  => 'POST',
      'header'  => "Content-Type: application/json\r\nX-Internal-Auth: $headerAuth",
      'content' => $json,
      'ignore_errors' => true,
      'timeout' => 30
    ]
  ]);
  $url = "http://127.0.0.1".$path;
  $body = @file_get_contents($url, false, $ctx);
  $status = 0;
  if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#',$http_response_header[0],$m)) $status=(int)$m[1];
  return [$status,$body?:'', $http_response_header??[]];
}
function run_cli($cmd, $stdin){
  $desc=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
  $p=proc_open($cmd,$desc,$pipes); if(!is_resource($p)) return [500,'', 'proc_open_failed'];
  fwrite($pipes[0], $stdin); fclose($pipes[0]);
  $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
  $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
  $code=proc_close($p);
  return [$code,$out,$err];
}

// ----- HTTP auth (only when served via Apache) -----
$secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
if (PHP_SAPI !== 'cli') {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); jerr(405,'Use POST with application/json'); }
  $hdr = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
  if (!$secret || !hash_equals($secret, $hdr)) jerr(401,'unauthorized');
}

// ----- Read request -----
$raw = (PHP_SAPI==='cli') ? stream_get_contents(STDIN) : file_get_contents('php://input');
$req = json_decode((string)$raw,true);
if(!is_array($req)) jerr(400,'invalid_json');

$provider = $req['provider'] ?? 'salesforce';
$userId   = $req['userId']   ?? '';
$intent   = $req['intent']   ?? null;
if($provider!=='salesforce') jerr(400,'only_salesforce_supported');
if($userId===''||!is_array($intent)) jerr(400,'userId_and_intent_required');

// ----- Resolve tenant via status endpoint (HTTP GET to local Apache) -----
$statusUrl = "http://127.0.0.1/auth_sf_status.php?provider=".rawurlencode($provider)."&userId=".rawurlencode($userId);
$STATUS_JSON = @file_get_contents($statusUrl);
if($STATUS_JSON===false) jerr(502,'status_unreachable');
$STATUS = json_decode($STATUS_JSON,true);
if(!is_array($STATUS) || empty($STATUS['tenantId'])) jerr(404, ['error'=>'tenant_not_found_for_user','userId'=>$userId]);
$tenantId = $STATUS['tenantId'];

// ----- Describe (via our internal shim) and inject meta into the intent -----
$object = $intent['object'] ?? '';
if($object==='') jerr(400,'intent.object_required');

list($dStatus,$dBody) = http_post_local('/internal/describe.php', json_encode([
  'provider'=>$provider,'userId'=>$userId,'object'=>$object
], JSON_UNESCAPED_SLASHES), $secret);
$fields = [];
if ($dStatus===200) {
  $dj = json_decode($dBody,true);
  if (is_array($dj) && isset($dj['fields']) && is_array($dj['fields'])) $fields = $dj['fields'];
}
// attach meta (compiler will start using this in the next step)
$intent['__meta'] = ['fields'=>$fields];

// ----- Compile intent -> SOQL (CLI) -----
list($cCode,$cOut,$cErr) = run_cli('php /app/src/intent_compile.php', json_encode($intent, JSON_UNESCAPED_SLASHES));
if($cCode!==0) jerr(502, $cOut!==''?$cOut: ['error'=>'compile_failed','stderr'=>$cErr]);

// parse "SOQL:\n<query>\n"
$soql = null;
if (preg_match('/^SOQL:\R(.+)\R?$/ms', $cOut, $m)) $soql = trim($m[1]);
if(!$soql) jerr(502,['error'=>'soql_parse_failed','out'=>$cOut]);

// ----- Execute SOQL (CLI) -----
$execReq = json_encode(['provider'=>$provider,'tenantId'=>$tenantId,'soql'=>$soql], JSON_UNESCAPED_SLASHES);
list($qCode,$qOut,$qErr) = run_cli('php /app/src/internal/query_soql.php', $execReq);
if($qCode!==0) jerr(502, $qOut!==''?$qOut: ['error'=>'query_failed','stderr'=>$qErr]);

// ----- Respond -----
$result = json_decode($qOut,true); if(!is_array($result)) jerr(502,['error'=>'bad_salesforce_json','body'=>$qOut]);
$out = [
  'provider'=>$provider,
  'userId'=>$userId,
  'tenantId'=>$tenantId,
  'action'=> $intent['action'] ?? null,
  'object'=> $object,
  'soql'  => $soql,
  'result'=> $result
];
header('Content-Type: application/json');
echo json_encode($out, JSON_UNESCAPED_SLASHES);
