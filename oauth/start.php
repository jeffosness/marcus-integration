<?php
// oauth/start.php — uses PUBLIC_BASE_URL, preserves state, forces consent to get refresh_token

$clientId  = getenv('SF_CLIENT_ID');
$public    = getenv('PUBLIC_BASE_URL');
$loginBase = getenv('SF_LOGIN_BASE') ?: 'https://login.salesforce.com';

if (!$clientId) { http_response_code(500); echo "Missing SF_CLIENT_ID"; exit; }
if (!$public)   { http_response_code(500); echo "Missing PUBLIC_BASE_URL"; exit; }

$redirect = rtrim($public, '/') . '/callback.php';
$state = (isset($_GET['state']) && $_GET['state'] !== '') ? $_GET['state'] : 'default';

$params = http_build_query([
  'response_type' => 'code',
  'client_id'     => $clientId,
  'redirect_uri'  => $redirect,
  'state'         => $state,
  'prompt'        => 'consent', // <- force new refresh_token
  // optional: include scopes if you want to be explicit and your app has them selected:
  // 'scope'        => 'api refresh_token openid',
]);

header('Location: ' . rtrim($loginBase, '/') . '/services/oauth2/authorize?' . $params, true, 302);
exit;
