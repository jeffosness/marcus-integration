<?php
declare(strict_types=1);

require __DIR__ . '/../src/lib/crm/DTO.php';
require __DIR__ . '/../src/lib/crm/CRMReadProviderInterface.php';

final class FakeSalesforceProvider implements CRMReadProviderInterface
{
    public function getAuthStatus(string $userRef): AuthStatus {
        return new AuthStatus(provider: 'salesforce', isConnected: true, connectedAtIso: date('c'), userRef: $userRef);
    }

    public function getContactById(string $userRef, string $id): ContactFull {
        return new ContactFull(
            id: $id,
            displayName: 'Ada Lovelace',
            firstName: 'Ada',
            lastName: 'Lovelace',
            phones: [new Phone('+15551234567', 'mobile', true)],
            emails: [new Email('ada@example.com', 'work', true)],
            addresses: [new Address('10 Down St', 'London', null, 'SW1A', 'UK', 'billing')],
            accountName: 'Analytical Engines Ltd',
            owner: new OwnerRef('005xx0000ABC', 'Alan Turing', 'alan@example.com'),
            notes: 'Demo contact for contract testing.',
            lastActivityAtIso: null,
            createdAtIso: '2020-01-02T03:04:05Z',
            updatedAtIso: date('c'),
            provider: 'salesforce',
            custom: ['sfRecordType' => 'Contact']
        );
    }

    public function searchContacts(string $userRef, SearchQuery $query): array {
        return [new ContactLite(
            id: '003xx0000123ABC',
            displayName: 'Ada Lovelace',
            phones: [new Phone('+15551234567', 'mobile', true)],
            emails: [new Email('ada@example.com', 'work', true)],
            provider: 'salesforce'
        )];
    }
}

function assert_true(bool $cond, string $msg): void {
    if (!$cond) { fwrite(STDERR, "ASSERTION FAILED: $msg\n"); exit(1); }
}

$prov = new FakeSalesforceProvider();

// 1) Auth
$auth = $prov->getAuthStatus('user-123');
echo "AuthStatus:\n", json_encode($auth, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n\n";
assert_true($auth instanceof AuthStatus, 'AuthStatus type');
assert_true($auth->provider === 'salesforce', 'provider=salesforce');
assert_true($auth->isConnected === true, 'isConnected=true');

// 2) Search
$list = $prov->searchContacts('user-123', new SearchQuery(q: 'ada', limit: 25, offset: 0));
echo "Search result (ContactLite[]):\n", json_encode($list, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n\n";
assert_true(is_array($list), 'search returns array');
if (!empty($list)) assert_true($list[0] instanceof ContactLite, 'rows are ContactLite');

// 3) Get by ID
$full = $prov->getContactById('user-123', '003xx0000123ABC');
echo "ContactFull:\n", json_encode($full, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n\n";
assert_true($full instanceof ContactFull, 'ContactFull type');
assert_true($full->id === '003xx0000123ABC', 'id matches');
assert_true($full->provider === 'salesforce', 'provider=salesforce');

echo "? ALL CONTRACT CHECKS PASSED\n";
