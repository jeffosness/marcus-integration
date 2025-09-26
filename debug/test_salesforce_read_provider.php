<?php
declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/DTO.php';
require __DIR__ . '/../src/lib/crm/CRMReadProviderInterface.php';
require __DIR__ . '/../src/lib/crm/SalesforceReadProvider.php';

// Tenant ID: pass as argv[1], or env ORG
$tenantId = $argv[1] ?? getenv('ORG') ?? '';
if ($tenantId === '') {
    fwrite(STDERR, "Usage: php debug/test_salesforce_read_provider.php <TENANT_ID>\n");
    exit(2);
}

$prov = new SalesforceReadProvider($tenantId);

// 1) Auth check
$auth = $prov->getAuthStatus('user-123');
echo "AuthStatus:\n", json_encode($auth, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n\n";

// 2) Try a very small search; OK if it returns 0 rows
$list = $prov->searchContacts('user-123', new SearchQuery(q: 'smith', limit: 3, offset: 0));
echo "Search returned ", count($list), " row(s)\n";
if (!empty($list)) {
    echo json_encode($list[0], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n\n";
    // 3) Fetch the first result's full record
    $full = $prov->getContactById('user-123', $list[0]->id);
    echo json_encode($full, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n\n";
}

echo "? SALESFORCE READ PROVIDER OK\n";
