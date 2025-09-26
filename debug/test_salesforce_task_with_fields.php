<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/SalesforceProvider.php';

$tenant = getenv('ORG') ?: '00D_UNKNOWN_TENANT';
$provider = new SalesforceProvider($tenant);

$contactId = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($contactId === '') { fwrite(STDERR, "Missing CONTACT_ID\n"); exit(2); }

$payload = [
    'subject'               => 'Marcus call (rich)',
    'status'                => 'Completed',
    'description'           => 'Duration + disposition test',
    'task_subtype'          => 'Call',       // 👈 important
    'call_type'             => 'Outbound',
    'call_disposition'      => 'Left Voicemail',
    'call_duration_seconds' => 65,
    'activity_date'         => date('Y-m-d'),
];

$r = $provider->createTaskOrCallLog($contactId, $payload);
if (!$r['ok']) {
    fwrite(STDERR, "Create failed (status={$r['status']}): " . ($r['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "OK createTask with fields. id={$r['id']} status={$r['status']}\n";

$tid = $r['id'];
$q = "SELECT Id, Subject, Status, WhoId, TaskSubtype, CallType, CallDisposition, CallDurationInSeconds, ActivityDate
      FROM Task WHERE Id = '$tid' LIMIT 1";
$check = $provider->query($q);
if (!$check['ok'] || $check['count'] < 1) { fwrite(STDERR, "Verify failed\n"); exit(2); }
$t = $check['records'][0];
printf(
    "Verify: Subtype=%s | CallType=%s | Dispo=%s | Dur=%s | ActivityDate=%s\n",
    $t['TaskSubtype'] ?? '(null)', $t['CallType'] ?? '(null)', $t['CallDisposition'] ?? '(null)',
    isset($t['CallDurationInSeconds']) ? (string)$t['CallDurationInSeconds'] : '(null)',
    $t['ActivityDate'] ?? '(null)'
);
