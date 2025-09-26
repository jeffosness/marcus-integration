<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/SalesforceProvider.php';

/**
 * Usage:
 *   docker compose exec -e ORG="$ORG" -e CONTACT_ID="003..." oauth php /app/debug/test_salesforce_provider_update.php
 * or:
 *   docker compose exec -e ORG="$ORG" oauth php /app/debug/test_salesforce_provider_update.php 003...
 */

$tenant = getenv('ORG') ?: '00D_UNKNOWN_TENANT';
$provider = new SalesforceProvider($tenant);

$id = getenv('CONTACT_ID') ?: ($argv[1] ?? '');
if ($id === '') {
    fwrite(STDERR, "Missing CONTACT_ID (env or arg). Use one of the Ids from the query test.\n");
    exit(2);
}

$desc = "Updated by ARKON at " . gmdate('c');
$update = $provider->updateContact($id, ['Description' => $desc]);

if (!$update['ok']) {
    fwrite(STDERR, "Update failed (status={$update['status']}): " . ($update['error'] ?? 'unknown') . "\n");
    exit(2);
}
echo "OK updateContact(). id={$update['id']} status={$update['status']}\n";

// Verify via SOQL
$check = $provider->query("SELECT Id, Description FROM Contact WHERE Id = '$id' LIMIT 1");
if (!$check['ok'] || $check['count'] < 1) {
    fwrite(STDERR, "Verification query failed.\n");
    exit(2);
}
$got = $check['records'][0]['Description'] ?? '(null)';
echo "Verify: Description='$got'\n";
