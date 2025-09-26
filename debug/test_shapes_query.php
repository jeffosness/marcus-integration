<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require __DIR__ . '/../src/lib/crm/CRMService.php';
require __DIR__ . '/../src/lib/crm/Shapes.php';

$provider = ProviderFactory::make('salesforce');
$svc = new CRMService($provider);

$r = $svc->findRecentContacts(3);

if (!Shapes::isQueryResult($r)) {
    fwrite(STDERR, "Query shape invalid: " . json_encode($r) . "\n");
    exit(2);
}

echo "Query shape OK (ok=" . ($r['ok'] ? 'true' : 'false') . ", count={$r['count']})\n";
if ($r['ok'] && $r['count'] > 0) {
    $first = $r['records'][0] ?? [];
    $id = $first['Id'] ?? '(no Id)';
    echo "Example Id: $id\n";
}
