<?php declare(strict_types=1);

require_once __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require_once __DIR__ . '/../src/lib/crm/CRMService.php';
require_once __DIR__ . '/../src/lib/crm/Shapes.php';

$cfg = ProviderConfig::fromEnv('salesforce'); // provided via ProviderFactory include
$provider = ProviderFactory::makeFromConfig($cfg);
$svc = new CRMService($provider);

$contactId = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($contactId === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg).\n");
    exit(2);
}

$opts = [
    'subject'               => 'Marcus call (shape)',
    'status'                => 'Completed',
    'description'           => 'Shape guard for logCall()',
    'task_subtype'          => 'Call',
    'call_type'             => 'Outbound',
    'call_disposition'      => 'Connected',
    'call_duration_seconds' => 33,
    'activity_date'         => date('Y-m-d'),
];

$r = $svc->logCall($contactId, $opts);

if (!Shapes::isUpdateResult($r)) {
    fwrite(STDERR, "logCall() shape INVALID: " . json_encode($r) . "\n");
    exit(2);
}
echo "logCall() shape OK (ok=" . ($r['ok'] ? 'true' : 'false') . ", status={$r['status']}, id={$r['id']})\n";
