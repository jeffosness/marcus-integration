<?php
// Debug callback: exchange code -> tokens, echo them, and store raw JSON.

header('Content-Type: text/html; charset=utf-8');

$code  = $_GET['code']  ?? '';
$state = $_GET['state'] ?? ''; // this is your tenantId in our flow

$loginUrl     = getenv('SF_LOGIN_URL') ?: 'https://login.salesforce.com';
$clientId     = getenv('SF_CLIENT_ID');
$clientSecret = getenv('SF_CLIENT_SECRET');
$redirectUri  = 'https://oauth.phoneburner.biz/callback_debug.php'; // THIS PAGE

$err = [];
if (!$code)        $err[] = 'missing code';
if (!$state)       $err[] = 'missing state (tenantId)';
if (!$clientId)    $err[] = 'missing SF_CLIENT_ID';
if (!$clientSecret)$err[] = 'missing SF_CLIENT_SECRET';
if (!$redirectUri) $err[] = 'missing redirectUri';
if ($err) { echo "<h1>Config Error</h1><pre>".htmlspecialchars(implode("\n",$err))."</pre>"; exit; }

// 1) Exchange the code for tokens
$tokenUrl = rtrim($loginUrl,'/').'/services/oauth2/token';
$post = http_build_query([
  'grant_type'    => 'authorization_code',
  'code'          => $code,
  'client_id'     => $clientId,
  'client_secret' => $clientSecret,
  'redirect_uri'  => $redirectUri,
], '', '&');

$ch = curl_init($tokenUrl);
curl_setopt_array($ch, [
  CURLOPT_POST            => true,
  CURLOPT_POSTFIELDS      => $post,
  CURLOPT_RETURNTRANSFER  => true,
  CURLOPT_HEADER          => true,
  CURLOPT_TIMEOUT         => 20,
]);
$resp = curl_exec($ch);
$errno = curl_errno($ch);
$errstr= curl_error($ch);
$hdrSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$httpCode= curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$headers = substr($resp, 0, $hdrSize);
$body    = substr($resp, $hdrSize);
$json    = json_decode($body, true);

// 2) Show exactly what we got
echo "<h1>OAuth Debug</h1>";
echo "<p><b>HTTP:</b> ".htmlspecialchars($httpCode)." | <b>cURL:</b> ".htmlspecialchars("$errno $errstr")."</p>";
echo "<h3>Token Endpoint</h3><pre>".htmlspecialchars($tokenUrl)."</pre>";
echo "<h3>Request (form)</h3><pre>".htmlspecialchars($post)."</pre>";
echo "<h3>Response Headers</h3><pre>".htmlspecialchars($headers)."</pre>";
echo "<h3>Response Body (raw)</h3><pre>".htmlspecialchars($body)."</pre>";

// 3) If tokens present, display nicely
$access  = $json['access_token']  ?? '';
$refresh = $json['refresh_token'] ?? '';
$inst    = $json['instance_url']  ?? '';
if ($access || $refresh) {
  echo "<h3>Parsed</h3>";
  echo "<p><b>Instance URL:</b> ".htmlspecialchars($inst)."</p>";
  echo "<p><b>Access Token:</b><br><textarea style='width:100%;height:80px;'>".htmlspecialchars($access)."</textarea></p>";
  echo "<p><b>Refresh Token:</b><br><textarea style='width:100%;height:80px;'>".htmlspecialchars($refresh)."</textarea></p>";
}

// 4) Store the raw JSON alongside encrypted data (plain for debugging)
$h = getenv('DB_HOST'); $n = getenv('DB_NAME'); $u = getenv('DB_USER'); $p = getenv('DB_PASS');
$mysqli = @new mysqli($h,$u,$p,$n);
if ($mysqli->connect_errno) {
  echo "<p style='color:red'>DB connect error: ".htmlspecialchars($mysqli->connect_error)."</p>";
} else {
  // Ensure temp column exists
  $mysqli->query("ALTER TABLE oauth_tokens ADD COLUMN data_raw TEXT NULL") || true;

  $tenantId = $mysqli->real_escape_string($state);
  $raw      = $mysqli->real_escape_string($body ?: '');
  // Upsert pattern
  $sql = "
    INSERT INTO oauth_tokens (tenant_id, data_enc, data_raw, updated_at)
    VALUES ('$tenantId', '', '$raw', NOW())
    ON DUPLICATE KEY UPDATE data_raw=VALUES(data_raw), updated_at=VALUES(updated_at)
  ";
  if (!$mysqli->query($sql)) {
    echo "<p style='color:red'>DB write error: ".htmlspecialchars($mysqli->error)."</p>";
  } else {
    echo "<p style='color:green'>Saved plaintext JSON to oauth_tokens.data_raw for tenant ".htmlspecialchars($state)."</p>";
    // Also show lengths for sanity
    $res = $mysqli->query("SELECT LENGTH(data_raw) AS raw_len, LENGTH(data_enc) AS enc_len, updated_at FROM oauth_tokens WHERE tenant_id='$tenantId'");
    if ($res) {
      $row = $res->fetch_assoc();
      echo "<pre>raw_len={$row['raw_len']}  enc_len={$row['enc_len']}  updated_at={$row['updated_at']}</pre>";
    }
  }
}
