<?php
require __DIR__ . '/../src/lib/token_client.php';
$t = get_fresh_token('00Dfn000006B849EAC');
$instance = rtrim($t['instance_url'], '/');
$access = $t['access_token'];

$soql = urlencode("SELECT Id, Subject, Status, ActivityDate, WhoId, WhatId, CallType, CallDisposition, CallDurationInSeconds, Description, CreatedById, CreatedDate FROM Task ORDER BY CreatedDate DESC LIMIT 5");
$url = "$instance/services/data/v61.0/query/?q=$soql";
$h = array('Authorization: Bearer ' . $access, 'Accept: application/json');

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP $code\n$body\n";
