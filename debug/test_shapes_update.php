<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require __DIR__ . '/../src/lib/crm/CRMService.php';
require __DIR__ . '/../src/lib/crm/Shapes.php';

$provider = ProviderFactory::make('salesforce');
$svc = new CRMService($provider);

$id = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($id === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg).\n");
    exit(2);
}

$desc = "Shape check update at " . gmdate('c');
$u = $svc->updateContactDescription($id, $desc);

if (!Shapes::isUpdateResult($u)) {
    fwrite(STDERR, "Update shape invalid: " . json_encode($u) . "\n");
    exit(2);
}

$status = $u['status'];
echo "Update shape OK (ok=" . ($u['ok'] ? 'true' : 'false') . ", status=$status, id={$u['id']})\n";
