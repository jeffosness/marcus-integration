<?php
require __DIR__ . '/../src/lib/token_client.php';

function http_patch(string $url, array $headers, array $body): array {
    $ch = curl_init($url);
    $json = json_encode($body, JSON_UNESCAPED_SLASHES);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
    curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) throw new RuntimeException("curl_error: $err");
    return array($code, $resp);
}

try {
    $t = get_fresh_token('00Dfn000006B849');

    // pick a recent Contact
    $soql = urlencode("SELECT Id FROM Contact ORDER BY LastModifiedDate DESC LIMIT 1");
    $qUrl = rtrim($t['instance_url'], '/') . "/services/data/v61.0/query?q={$soql}";
    $qh = array('Authorization: Bearer ' . $t['access_token'], 'Accept: application/json');
    $ch = curl_init($qUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $qh);
    $qBody = curl_exec($ch);
    $qCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $qErr  = curl_error($ch);
    curl_close($ch);
    if ($qBody === false) throw new RuntimeException("curl_error: $qErr");
    if ($qCode !== 200) throw new RuntimeException("query_http_$qCode: $qBody");
    $data = json_decode($qBody, true);
    if (empty($data['records'][0]['Id'])) throw new RuntimeException('no_contact_found');
    $contactId = $data['records'][0]['Id'];

    // update without If-Match
    $uUrl = rtrim($t['instance_url'], '/') . "/services/data/v61.0/sobjects/Contact/$contactId";
    $uh = array('Authorization: Bearer ' . $t['access_token'], 'Content-Type: application/json');
    $note = 'ARKON test update ' . gmdate('c');
    list($code, $resp) = http_patch($uUrl, $uh, array('Description' => $note));

    echo "PATCH HTTP $code\n";
    echo "ContactId: $contactId\n";
    echo "Body: $resp\n";
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
