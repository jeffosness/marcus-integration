<?php declare(strict_types=1);

require_once __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require_once __DIR__ . '/../src/lib/crm/CRMService.php';

$cfg = ProviderConfig::fromEnv('salesforce'); // Provided by ProviderFactory's require_once
$provider = ProviderFactory::makeFromConfig($cfg);
$svc = new CRMService($provider);

$contactId = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($contactId === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg).\n");
    exit(2);
}

$r = $svc->logCompletedCall($contactId, 'Marcus call (service)', 'Logged via CRMService smoke test');
if (!$r['ok']) {
    fwrite(STDERR, "Service logCompletedCall failed (status={$r['status']}): " . ($r['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "Service OK logCompletedCall(). id={$r['id']} status={$r['status']}\n";
