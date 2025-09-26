<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/SalesforceProvider.php';

// Resolve tenant from env or fallback to a placeholder (will fail clearly if not set)
$tenant = getenv('ORG') ?: '00D_UNKNOWN_TENANT';
$provider = new SalesforceProvider($tenant);

// Simple SOQL for smoke test (adjust fields as you like)
$soql = "SELECT Id, FirstName, LastName, Email FROM Contact ORDER BY CreatedDate DESC LIMIT 3";
$result = $provider->query($soql);

if (!$result['ok']) {
    fwrite(STDERR, "Query failed: " . ($result['error'] ?? 'unknown') . "\n");
    exit(2);
}

echo "OK query(). count={$result['count']}\n";
foreach ($result['records'] as $i => $row) {
    $id = $row['Id'] ?? '(no Id)';
    $name = trim(($row['FirstName'] ?? '') . ' ' . ($row['LastName'] ?? ''));
    $email = $row['Email'] ?? '';
    echo sprintf(" - #%d %s | %s | %s\n", $i+1, $id, $name, $email);
}
