<?php
require __DIR__ . '/../src/lib/token_client.php';

function http_get(string $url, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) throw new RuntimeException("curl_error: $err");
    return [$code, $body];
}

try {
    $t = get_fresh_token('00Dfn000006B849');
    $soql = urlencode("SELECT Id, Name, Phone, Email FROM Contact ORDER BY LastModifiedDate DESC LIMIT 5");
    $url  = rtrim($t['instance_url'], '/') . "/services/data/v61.0/query?q={$soql}";

    [$code, $body] = http_get($url, [
        'Authorization: Bearer ' . $t['access_token'],
        'Accept: application/json',
    ]);

    echo "HTTP $code\n";
    echo $body . "\n";
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
