<?php declare(strict_types=1);

require_once __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require_once __DIR__ . '/../src/lib/crm/CRMService.php';
// Do NOT include ProviderConfig.php twice; use require_once:
require_once __DIR__ . '/../src/lib/crm/ProviderConfig.php';

$cfg = ProviderConfig::fromEnv('salesforce');
$provider = ProviderFactory::makeFromConfig($cfg);
$svc = new CRMService($provider);

$id = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($id === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg).\n");
    exit(2);
}

$desc = "Updated via ProviderConfig at " . gmdate('c');
$u = $svc->updateContactDescription($id, $desc);

if (!$u['ok']) {
    fwrite(STDERR, "Config update error (status={$u['status']}): " . ($u['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "Config OK updateContactDescription(). id={$u['id']} status={$u['status']}\n";
