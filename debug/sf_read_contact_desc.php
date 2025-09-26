<?php
require __DIR__ . '/../src/lib/token_client.php';
$t = get_fresh_token('00Dfn000006B849EAC');
$id = '003fn000002t8OHAAY'; // from your last output
$url = rtrim($t['instance_url'], '/') . "/services/data/v61.0/sobjects/Contact/$id?fields=Id,Description";
$h = array('Authorization: Bearer ' . $t['access_token'], 'Accept: application/json');
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
echo "HTTP $code\n$body\n";
