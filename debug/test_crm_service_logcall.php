<?php declare(strict_types=1);

require_once __DIR__ . '/../src/lib/crm/ProviderFactory.php';
require_once __DIR__ . '/../src/lib/crm/CRMService.php';

$cfg = ProviderConfig::fromEnv('salesforce'); // via factory include
$provider = ProviderFactory::makeFromConfig($cfg);
$svc = new CRMService($provider);

$contactId = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($contactId === '') { fwrite(STDERR, "Missing CONTACT_ID\n"); exit(2); }

$opts = [
    'subject'               => 'Marcus call (service rich)',
    'status'                => 'Completed',
    'description'           => 'Logged via logCall()',
    'task_subtype'          => 'Call',
    'call_type'             => 'Outbound',
    'call_disposition'      => 'Connected',
    'call_duration_seconds' => 42,
    'activity_date'         => date('Y-m-d'),
];

$r = $svc->logCall($contactId, $opts);
if (!$r['ok']) {
    fwrite(STDERR, "logCall failed (status={$r['status']}): " . ($r['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "Service OK logCall(). id={$r['id']} status={$r['status']}\n";
