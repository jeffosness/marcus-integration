<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require __DIR__ . '/../src/lib/crm/CRMService.php';

$provider = ProviderFactory::make('salesforce');
$svc = new CRMService($provider);

$id = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($id === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg).\n");
    exit(2);
}
$desc = "Updated by CRMService at " . gmdate('c');

$u = $svc->updateContactDescription($id, $desc);
if (!$u['ok']) {
    fwrite(STDERR, "Service update error (status={$u['status']}): " . ($u['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "Service OK updateContactDescription(). id={$u['id']} status={$u['status']}\n";
