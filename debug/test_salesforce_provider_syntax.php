<?php declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/SalesforceProvider.php';

$tenant = getenv('ORG') ?: 'UNKNOWN';
$p = new SalesforceProvider($tenant);
echo "SalesforceProvider skeleton loaded (tenant={$p->getTenantId()}, api={$p->getApiVersion()})\n";
