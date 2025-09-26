<?php
require __DIR__ . '/../src/lib/token_client.php';
$t = get_fresh_token('00Dfn000006B849EAC'); // 18-char tenant
$instance = rtrim($t['instance_url'], '/');
$access   = $t['access_token'];

// Use a known Contact for WhoId (from your earlier tests)
$whoId = '003fn000002t8OIAAY';

$payload = [
  'Subject' => 'Marcus call (canonical)',
  'Status' => 'Completed',
  'ActivityDate' => gmdate('Y-m-d'),
  'WhoId' => $whoId,
  'CallType' => 'Outbound',
  'CallDisposition' => 'Connected',
  'CallDurationInSeconds' => 37,
  'Description' => 'Canonical mapping smoke test from MCP debug script'
];

$url = "$instance/services/data/v61.0/sobjects/Task/";
$h = [
  'Authorization: Bearer ' . $access,
  'Accept: application/json',
  'Content-Type: application/json'
];

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP $code\n$body\n";
