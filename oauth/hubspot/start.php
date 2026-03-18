<?php
declare(strict_types=1);

function http400($m){ http_response_code(400); echo $m; exit; }
function http500($m){ http_response_code(500); echo $m; exit; }
function b64url_decode_safe(string $s): string { $r=strlen($s)%4; if($r)$s.=str_repeat('=',4-$r); return base64_decode(strtr($s,'-_','+/')); }

$clientId = getenv('HS_CLIENT_ID');
$public   = getenv('PUBLIC_BASE_URL');
$secret   = getenv('TOKEN_SERVICE_SHARED_SECRET');
$login    = getenv('HS_LOGIN_BASE') ?: 'https://app.hubspot.com';
$scopes   = trim(getenv('HS_SCOPES') ?: 'oauth crm.objects.contacts.read crm.objects.companies.read crm.schemas.contacts.read crm.schemas.companies.read');

if(!$clientId||!$public||!$secret) http500('Missing HS_CLIENT_ID / PUBLIC_BASE_URL / TOKEN_SERVICE_SHARED_SECRET');

$stateRaw = $_GET['state'] ?? ''; if ($stateRaw===''||strpos($stateRaw,'.')===false) http400('Missing or invalid state');
[$p64,$s64] = explode('.',$stateRaw,2);
if (!hash_equals(hash_hmac('sha256',$p64,$secret,true), b64url_decode_safe($s64))) http400('State signature mismatch');
$payload = json_decode(b64url_decode_safe($p64), true);
if (!is_array($payload) || ($payload['provider']??'')!=='hubspot' || empty($payload['userId']) || empty($payload['exp']) || time()>(int)$payload['exp']) {
  http400('State invalid/expired');
}

$authorize = rtrim($login,'/') . '/oauth/authorize';
$redirect  = rtrim($public,'/') . '/callback_hs.php'; // registered in your HubSpot app

$params = [
  'client_id'    => $clientId,
  'redirect_uri' => $redirect,
  'scope'        => $scopes,   // EXACTLY what your app has selected
  'state'        => $stateRaw,
];
header('Location: '.$authorize.'?'.http_build_query($params), true, 302); exit;
