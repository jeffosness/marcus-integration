<?php declare(strict_types=1);

require_once __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require_once __DIR__ . '/../src/lib/crm/CRMService.php';
require_once __DIR__ . '/../src/lib/crm/Shapes.php';

$cfg = ProviderConfig::fromEnv('salesforce'); // comes via ProviderFactory's include
$provider = ProviderFactory::makeFromConfig($cfg);
$svc = new CRMService($provider);

$contactId = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($contactId === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg).\n");
    exit(2);
}

$r = $svc->logCompletedCall($contactId, 'Marcus call (shape test)', 'Checking shape for Task create');
if (!Shapes::isUpdateResult($r)) {
    fwrite(STDERR, "Task create shape INVALID: " . json_encode($r) . "\n");
    exit(2);
}
echo "Task create shape OK (ok=" . ($r['ok'] ? 'true' : 'false') . ", status={$r['status']}, id={$r['id']})\n";
