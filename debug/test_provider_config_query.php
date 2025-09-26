<?php declare(strict_types=1);

require_once __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require_once __DIR__ . '/../src/lib/crm/CRMService.php';
// Do NOT include ProviderConfig.php directly; Factory already requires it.
// If you want to reference it explicitly, use require_once:
require_once __DIR__ . '/../src/lib/crm/ProviderConfig.php';

$cfg = ProviderConfig::fromEnv('salesforce');
$provider = ProviderFactory::makeFromConfig($cfg);
$svc = new CRMService($provider);

$r = $svc->findRecentContacts(3);
if (!$r['ok']) {
    fwrite(STDERR, "Config query error: " . ($r['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "Config OK findRecentContacts(). count={$r['count']}\n";
