<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require __DIR__ . '/../src/lib/crm/CRMService.php';

$provider = ProviderFactory::make('salesforce'); // pulls ORG from env if not provided
$svc = new CRMService($provider);

$r = $svc->findRecentContacts(3);
if (!$r['ok']) {
    fwrite(STDERR, "Service query error: " . ($r['error'] ?? 'unknown') . "\n");
    exit(2);
}

echo "Service OK findRecentContacts(). count={$r['count']}\n";
foreach ($r['records'] as $i => $row) {
    $id = $row['Id'] ?? '(no Id)';
    $name = trim(($row['FirstName'] ?? '') . ' ' . ($row['LastName'] ?? ''));
    $email = $row['Email'] ?? '';
    echo sprintf(" - #%d %s | %s | %s\n", $i+1, $id, $name, $email);
}
