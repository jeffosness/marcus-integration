<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/SalesforceProvider.php';

/**
 * Usage:
 *   docker compose exec -e ORG="$ORG" -e CONTACT_ID="003..." oauth php /app/debug/test_salesforce_provider_task.php
 * or:
 *   docker compose exec -e ORG="$ORG" oauth php /app/debug/test_salesforce_provider_task.php 003...
 */

$tenant = getenv('ORG') ?: '00D_UNKNOWN_TENANT';
$provider = new SalesforceProvider($tenant);

$contactId = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($contactId === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg).\n");
    exit(2);
}

$payload = [
    'subject'     => 'Marcus call',
    'status'      => 'Completed',
    'description' => 'Logged by ARKON smoke test',
];

$create = $provider->createTaskOrCallLog($contactId, $payload);
if (!$create['ok']) {
    fwrite(STDERR, "Create Task failed (status={$create['status']}): " . ($create['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "OK createTaskOrCallLog(). id={$create['id']} status={$create['status']}\n";

// Optional: verify Task exists by reading it back
$tid = $create['id'];
$check = $provider->query("SELECT Id, Subject, Status, WhoId FROM Task WHERE Id = '$tid' LIMIT 1");
if (!$check['ok'] || $check['count'] < 1) {
    fwrite(STDERR, "Verification query failed.\n");
    exit(2);
}
$row = $check['records'][0];
echo "Verify: Task Subject='{$row['Subject']}' Status='{$row['Status']}' WhoId='{$row['WhoId']}'\n";
