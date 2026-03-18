<?php
declare(strict_types=1);

/**
 * Live read-only HubSpot provider (Step 3: contact fields describe from HubSpot API).
 */

require_once __DIR__ . '/DTO.php';
require_once __DIR__ . '/CRMReadProviderInterface.php';
require_once __DIR__ . '/../token_client.php'; // for get_fresh_token_hubspot()

final class HubSpotReadProvider implements CRMReadProviderInterface
{
    private string $tenantId;

    public function __construct(string $tenantId)
    {
        $this->tenantId = $tenantId;
    }

    // ---- Phase 1: objects list (unchanged) ----
    public function listObjects(string $userRef): array
    {
        return ['contact','company','deal','call'];
    }

    // ---- Step 3: live describe for contact via HubSpot Properties API ----
    public function describeObjectFields(string $userRef, string $object): array
    {
        $object = strtolower($object);
        if ($object !== 'contact') {
            throw new \InvalidArgumentException("Unsupported object '$object' (Step 3 supports 'contact' only).");
        }

        [$props, $wellKnown] = $this->fetchHubSpotPropertiesForContacts();

        // Map HubSpot property metadata to our canonical field schema
        $fields = [];

        // Well-known virtual/system fields first (stable names)
        $fields[] = [
            'name'      => 'id',            // our canonical id alias for hs_object_id
            'label'     => 'ID',
            'type'      => 'id',
            'nullable'  => false,
            'filterOps' => ['eq','in','neq'],
            'sortable'  => true,
        ];
        if ($wellKnown['createdate']) {
            $fields[] = [
                'name'      => 'createdat',
                'label'     => 'Created At',
                'type'      => 'datetime',
                'nullable'  => false,
                'filterOps' => ['eq','neq','gt','gte','lt','lte','between'],
                'sortable'  => true,
            ];
        }
        if ($wellKnown['lastmodifieddate']) {
            $fields[] = [
                'name'      => 'updatedat',
                'label'     => 'Updated At',
                'type'      => 'datetime',
                'nullable'  => false,
                'filterOps' => ['eq','neq','gt','gte','lt','lte','between'],
                'sortable'  => true,
            ];
        }

        // Now map all HubSpot properties (dedup if they collide with the “well-knowns” above)
        foreach ($props as $p) {
            // $p: associative array from HubSpot properties API
            $name   = strtolower((string)($p['name'] ?? ''));
            $label  = (string)($p['label'] ?? $name);
            if ($name === '' || $name === 'hs_object_id' || $name === 'createdate' || $name === 'lastmodifieddate') {
                // already represented by our stable aliases above
                continue;
            }

            [$type, $filterOps] = $this->mapHubSpotTypeToCanonical($p);
            $fields[] = [
                'name'      => $name,
                'label'     => $label,
                'type'      => $type,
                'nullable'  => !empty($p['formField']) ? true : true, // conservative default
                'filterOps' => $filterOps,
                'sortable'  => true,
            ];
        }

        return [
            'provider' => 'hubspot',
            'object'   => 'contact',
            'fields'   => $fields,
        ];
    }

public function getAuthStatus(string $userRef): AuthStatus
{
    // If this provider was created without a tenant id, report disconnected.
    $tenantId = $this->tenantId ?? '';
    if ($tenantId === '') {
        return new AuthStatus(false, 'hubspot', null, null);
    }

    try {
        // If we can fetch a fresh token, we’re connected.
        $tok = get_fresh_token_hubspot($tenantId); // ['access_token'=>..., 'expires_at'=>int?]
        $expires = isset($tok['expires_at']) ? (int)$tok['expires_at'] : null;
        return new AuthStatus(true, 'hubspot', $tenantId, $expires);
    } catch (\Throwable $e) {
        // Token fetch failed => treat as disconnected
        return new AuthStatus(false, 'hubspot', $tenantId, null, 'token_error');
    }
}


public function searchObjectFields(string $userRef, string $object, string $q): array
{
    $object = strtolower($object);
    if ($object !== 'contact') {
        throw new \InvalidArgumentException("Unsupported object '$object'");
    }

    [$props, $wellKnown] = $this->fetchHubSpotPropertiesForContacts();

    $out = [];

    // Stable aliases (exist even if HubSpot property names differ)
    $aliases = [];
    $aliases[] = ['name'=>'id','label'=>'ID','type'=>'id'];
    if ($wellKnown['createdate'])       $aliases[] = ['name'=>'createdat','label'=>'Created At','type'=>'datetime'];
    if ($wellKnown['lastmodifieddate']) $aliases[] = ['name'=>'updatedat','label'=>'Updated At','type'=>'datetime'];

    // Apply text filter `$q` (case-insensitive) to name/label
    $qnorm = mb_strtolower(trim($q ?? ''));
    $match = function(array $f) use ($qnorm): bool {
        if ($qnorm === '') return true;
        return (
            str_contains(mb_strtolower($f['name']),  $qnorm) ||
            str_contains(mb_strtolower($f['label']), $qnorm)
        );
    };

    foreach ($aliases as $f) {
        if ($match($f)) $out[] = $f;
    }

    foreach ($props as $p) {
        $name  = strtolower((string)($p['name']  ?? ''));
        $label = (string)($p['label'] ?? $name);
        if ($name === '' || in_array($name, ['hs_object_id','createdate','lastmodifieddate'], true)) {
            continue; // covered by aliases
        }
        [$type, $_ops] = $this->mapHubSpotTypeToCanonical($p);
        $f = ['name'=>$name, 'label'=>$label, 'type'=>$type];
        if ($match($f)) $out[] = $f;
    }

    // Return a simple list (GPTs like short objects: name/label/type)
    return [
        'provider' => 'hubspot',
        'object'   => 'contact',
        'fields'   => $out,
    ];
}



/**
 * Fetch properties for contacts from HubSpot.
 * @return array{0: array<int, array>, 1: array{createdate: bool, lastmodifieddate: bool}}
 */
private function fetchHubSpotPropertiesForContacts(): array
{
    // Reuse the authenticated GET helper you already have
    $j = $this->hsGet('https://api.hubapi.com/crm/v3/properties/contacts');
    $results = is_array($j) && isset($j['results']) && is_array($j['results']) ? $j['results'] : [];

    // Track presence of createdate / lastmodifieddate to expose stable aliases
    $hasCreate = false;
    $hasUpdate = false;
    foreach ($results as $p) {
        $n = strtolower((string)($p['name'] ?? ''));
        if ($n === 'createdate')       $hasCreate = true;
        if ($n === 'lastmodifieddate') $hasUpdate = true;
    }

    return [$results, ['createdate' => $hasCreate, 'lastmodifieddate' => $hasUpdate]];
}



/** Map our neutral ops -> HubSpot ops */
private function mapOpToHubSpot(string $op, string $typeHint = 'string'): string {
    $op = strtolower($op);
    return match ($op) {
        'eq'          => 'EQ',
        'neq'         => 'NEQ',
        'gt'          => 'GT',
        'gte'         => 'GTE',
        'lt'          => 'LT',
        'lte'         => 'LTE',
        'between'     => 'BETWEEN',
        'in'          => 'IN',
        'not_in'      => 'NOT_IN',
        'contains'    => 'CONTAINS_TOKEN',
        'not_contains'=> 'NOT_CONTAINS_TOKEN',
        'startswith'  => 'LIKE',     // will prefix value with "xxx%"
        'endswith'    => 'LIKE',     // will prefix with "%xxx"
        default       => 'EQ',
    };
}

/** Normalize a single value or array for HS search JSON */
private function normalizeValueForOp(string $hsOp, mixed $value, string $op): mixed {
    if ($hsOp === 'BETWEEN') {
        // Expect [min,max]
        if (!is_array($value) || count($value) !== 2) {
            throw new \InvalidArgumentException("BETWEEN expects [min,max]");
        }
        return ['from' => $value[0], 'to' => $value[1]];
    }
    if ($hsOp === 'IN' || $hsOp === 'NOT_IN') {
        if (!is_array($value)) $value = [$value];
        return $value;
    }
    if ($hsOp === 'LIKE') {
        $s = (string)$value;
        if (strtolower($op) === 'startswith') return $s . '%';
        if (strtolower($op) === 'endswith')   return '%' . $s;
        // fallback contains-like
        return '%' . $s . '%';
    }
    // scalar
    if (is_array($value)) {
        // Unwrap trivial single-element arrays to scalars
        if (count($value) === 1) return array_values($value)[0];
        // Otherwise leave array; HS will reject if op doesn't accept arrays
    }
    return $value;
}



public function queryObjectRecords(
    string $userRef,
    string $object,
    ?array $select,
    array $where,
    ?array $orderBy,
    int $limit,
    int $offset
): array {
    $object = strtolower($object);
    if ($object !== 'contact') {
        throw new \InvalidArgumentException("Unsupported object '$object'");
    }

    // Build properties list
    $baseProps = ['email','firstname','lastname','phone','mobilephone','createdate','lastmodifieddate','hs_object_id'];
    $props = $baseProps;
    if (is_array($select) && $select) {
        // keep canonical + requested unique props
        foreach ($select as $s) {
            $s = (string)$s;
            if ($s !== '' && !in_array($s, $props, true)) $props[] = $s;
        }
    }

    // Build filters (AND for MVP).
    // Expect each where item like: ['field'=>'email','op'=>'eq','value'=>'foo@bar.com']
    $filters = [];
    foreach ($where as $cond) {
        if (!is_array($cond)) continue;
        $field = (string)($cond['field'] ?? '');
        $op    = (string)($cond['op']    ?? 'eq');
        $val   = $cond['value'] ?? null;
        if ($field === '') continue;

        $hsOp = $this->mapOpToHubSpot($op);
        $val  = $this->normalizeValueForOp($hsOp, $val, $op);

        $filters[] = [
            'propertyName' => $field,
            'operator'     => $hsOp,
            'value'        => $val,
        ];
    }

    $body = [
        'properties' => $props,
        'limit'      => max(1, min(100, $limit ?: 25)),
    ];

    if ($filters) {
        $body['filterGroups'] = [['filters' => $filters]]; // AND semantics
    }

    // Sorts
    // orderBy like: [['field'=>'createdate','dir'=>'desc']]
    if (is_array($orderBy) && $orderBy) {
        $sorts = [];
        foreach ($orderBy as $ob) {
            if (!is_array($ob)) continue;
            $f = (string)($ob['field'] ?? '');
            if ($f === '') continue;
            $dir = strtolower((string)($ob['dir'] ?? 'asc')) === 'desc' ? 'DESCENDING' : 'ASCENDING';
            $sorts[] = ['propertyName' => $f, 'direction' => $dir];
        }
        if ($sorts) $body['sorts'] = $sorts;
    }

    // Offset handling:
    // Our interface uses numeric offset; HS uses 'after' cursor.
    // For MVP: if offset > 0 and is numeric, pass it as 'after' (treat as cursor).
    if ($offset > 0) {
        $body['after'] = (string)$offset;
    }

    $res = $this->hsPost('https://api.hubapi.com/crm/v3/objects/contacts/search', $body);

    $rows = [];
    foreach (($res['results'] ?? []) as $r) {
        $p = $r['properties'] ?? [];
        $rows[] = [
            'id'    => (string)($r['id'] ?? ''),
            'fields'=> $p,
            '_raw'  => $r,
        ];
    }

    $nextCursor = null;
    if (isset($res['paging']['next']['after'])) {
        $nextCursor = (string)$res['paging']['next']['after'];
    }

    // Return shape: neutral, includes a nextCursor the MCP can feed back as "offset"
    return [
        'object'     => 'contact',
        'count'      => count($rows),
        'rows'       => $rows,
        'nextCursor' => $nextCursor, // if non-null, client can pass as "offset" for next page
    ];
}

    /**
     * Map HubSpot property type/fieldType to our canonical types + filter ops.
     * @param array $p HubSpot property (one item from results)
     * @return array{0:string,1:array<int,string>}
     */
// --- add near top of class private helpers ---
private function hsHeaders(): array {
    $tok = get_fresh_token_hubspot($this->tenantId); // ['access_token'=>...]
    return [
        'Authorization: Bearer ' . $tok['access_token'],
        'Accept: application/json',
        'Content-Type: application/json',
    ];
}

private function hsGet(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $this->hsHeaders(),
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err) throw new \RuntimeException('HS GET curl: ' . $err);
    $j = $raw ? json_decode($raw, true) : null;
    if ($code !== 200 || !is_array($j)) {
        throw new \RuntimeException('HS GET http ' . $code . ' body=' . substr((string)$raw,0,300));
    }
    return $j;
}

private function hsPost(string $url, array $body): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $this->hsHeaders(),
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_SLASHES),
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err) throw new \RuntimeException('HS POST curl: ' . $err);
    $j = $raw ? json_decode($raw, true) : null;
    if ($code !== 200 || !is_array($j)) {
        throw new \RuntimeException('HS POST http ' . $code . ' body=' . substr((string)$raw,0,300));
    }
    return $j;
}

// --- implement interface methods ---
public function searchContacts(string $userRef, SearchQuery $query): array
{
    // Properties we want back
    $props = ['email','firstname','lastname','phone','mobilephone','createdate','lastmodifieddate'];

    // Build filters
    $filterGroups = [];
    $filters = [];

    if ($query->email) {
        $filters[] = ['propertyName' => 'email', 'operator' => 'EQ', 'value' => $query->email];
    }
    if ($query->phone) {
        // HubSpot doesn’t have a single normalized phone field; try both contains
        $filterGroups[] = ['filters' => [['propertyName' => 'phone', 'operator' => 'CONTAINS_TOKEN', 'value' => $query->phone]]];
        $filterGroups[] = ['filters' => [['propertyName' => 'mobilephone', 'operator' => 'CONTAINS_TOKEN', 'value' => $query->phone]]];
    }
    // Free-text query (HS supports "query" for full-text)
    $body = [
        'properties'   => $props,
        'limit'        => max(1, min(50, (int)$query->limit)),
    ];

    if ($filters) {
        $filterGroups[] = ['filters' => $filters];
    }
    if ($filterGroups) {
        $body['filterGroups'] = $filterGroups;
    }
    if ($query->q) {
        $body['query'] = $query->q;
    }

    // NOTE: HS paging uses 'after' tokens, not numeric offsets.
    // For MVP we only support first page (offset ignored unless 0).
    $res = $this->hsPost('https://api.hubapi.com/crm/v3/objects/contacts/search', $body);
    $rows = [];
    foreach (($res['results'] ?? []) as $r) {
        $p = $r['properties'] ?? [];
        $rows[] = [
            'id'          => (string)($r['id'] ?? ''),
            'displayName' => trim(($p['firstname'] ?? '') . ' ' . ($p['lastname'] ?? '')),
            'email'       => $p['email']        ?? null,
            'phone'       => $p['phone']        ?? null,
            'mobile'      => $p['mobilephone']  ?? null,
            'createdAt'   => $p['createdate']   ?? null,
            'updatedAt'   => $p['lastmodifieddate'] ?? null,
            '_raw'        => $r, // handy while iterating
        ];
    }
    return $rows;
}

public function getContactById(string $userRef, string $id): ContactFull
{
    // Ask HubSpot for a specific contact with the props we care about
    $props = ['email','firstname','lastname','phone','mobilephone','createdate','lastmodifieddate'];
    $qs = 'properties=' . implode('&properties=', array_map('rawurlencode', $props));

    // Fetch the record
    $j = $this->hsGet('https://api.hubapi.com/crm/v3/objects/contacts/' . rawurlencode($id) . '?' . $qs);
    $p = $j['properties'] ?? [];

// --- Build fields in correct types ---
$firstName = isset($p['firstname']) ? trim((string)$p['firstname']) : null;
if ($firstName === '') $firstName = null;

$lastName  = isset($p['lastname']) ? trim((string)$p['lastname']) : null;
if ($lastName === '') $lastName = null;

// Primary email (optional)
$primaryEmail = null;
if (!empty($p['email'])) {
    $primaryEmail = trim((string)$p['email']);
    if ($primaryEmail === '') $primaryEmail = null;
}

// Primary phone preference
$primaryPhone = null;
if (!empty($p['phone'])) {
    $primaryPhone = trim((string)$p['phone']);
} elseif (!empty($p['mobilephone'])) {
    $primaryPhone = trim((string)$p['mobilephone']);
}

// Phones array (unique, non-empty)
$phones = [];
foreach ([$p['phone'] ?? null, $p['mobilephone'] ?? null] as $ph) {
    $ph = is_string($ph) ? trim($ph) : null;
    if ($ph !== null && $ph !== '' && !in_array($ph, $phones, true)) {
        $phones[] = $ph;
    }
}

// Emails array (primary first if present)
$emails = [];
if ($primaryEmail !== null) {
    $emails[] = $primaryEmail;
}

// Addresses: none from this endpoint
$addresses = [];

// Account name, owner, notes: not fetched here
$accountName = null;
$owner = null;   // type ?OwnerRef
$notes = null;

// Timestamps (ISO strings as HS returns)
$createdIso = $p['createdate']       ?? null;
$updatedIso = $p['lastmodifieddate'] ?? null;
$lastActIso = null; // not available from this call

// Provider label and a safe custom payload
$provider = 'hubspot';
$custom   = ['_raw' => $j]; // or [] if you prefer

return new ContactFull(
    (string)($j['id'] ?? ''),                                 // 1 id
    trim(($firstName ?? '') . ' ' . ($lastName ?? '')),       // 2 displayName
    $firstName,                                               // 3 firstName
    $lastName,                                                // 4 lastName
    $phones,                                                  // 5 phones
    $emails,                                                  // 6 emails
    $addresses,                                               // 7 addresses
    $accountName,                                             // 8 accountName
    $owner,                                                   // 9 owner (?OwnerRef)
    $notes,                                                   // 10 notes
    $lastActIso,                                              // 11 lastActivityAtIso
    $createdIso,                                              // 12 createdAtIso
    $updatedIso,                                              // 13 updatedAtIso
    $provider,                                                // 14 provider
    $custom                                                   // 15 custom
);
}



public function query(string $object, array $select = ['*'], array $where = [], int $limit = 20, int $offset = 0): array
{
    $object = strtolower($object);
    if ($object !== 'contact') {
        throw new \InvalidArgumentException("Unsupported object for HubSpot query(): $object");
    }

    // 1) Build properties list
    $baseProps = ['email','firstname','lastname','phone','mobilephone','createdate','lastmodifieddate'];
    $props = $baseProps;
    if ($select !== ['*']) {
        foreach ($select as $s) {
            $s = (string)$s;
            if ($s !== '' && !in_array($s, $props, true)) $props[] = $s;
        }
    }

    // 2) Build filters (AND semantics for MVP)
    $filters = [];
    foreach ($where as $cond) {
        if (!is_array($cond)) continue;
        $field = (string)($cond['field'] ?? '');
        $op    = (string)($cond['op']    ?? 'eq');
        $val   = $cond['value'] ?? null;
        if ($field === '') continue;

        $hsOp = $this->mapOpToHubSpot($op);
        $val  = $this->normalizeValueForOp($hsOp, $val, $op);

        $filters[] = [
            'propertyName' => $field,
            'operator'     => $hsOp,
            'value'        => $val,
        ];
    }

    $body = [
        'properties' => $props,
        'limit'      => max(1, min(100, $limit ?: 25)),
    ];
    if ($filters) {
        $body['filterGroups'] = [['filters' => $filters]];
    }

    // HubSpot uses cursor "after", not numeric offset.
    // For MVP treat offset as a cursor token if > 0 and stringable.
    if ($offset) {
        $body['after'] = (string)$offset;
    }

    // 3) Call HubSpot
    $res = $this->hsPost('https://api.hubapi.com/crm/v3/objects/contacts/search', $body);

    // 4) Normalize
    $records = [];
    foreach (($res['results'] ?? []) as $r) {
        $p = is_array($r['properties'] ?? null) ? $r['properties'] : [];
        // expose id as 'id' and pass properties as-is (so selects match field names)
        $row = array_merge(['id' => (string)($r['id'] ?? '')], $p);

        // If select != ['*'], project fields; always keep 'id'
        if ($select !== ['*']) {
            $proj = ['id' => $row['id']];
            foreach ($select as $f) {
                if (array_key_exists($f, $row)) $proj[$f] = $row[$f];
            }
            $row = $proj;
        }

        $records[] = $row;
    }

    // 5) Pagination hints
    $nextAfter = $res['paging']['next']['after'] ?? null;
    $hasMore   = $nextAfter !== null;

    // We don’t get a true total; report page count for totalSize
    $totalSize = count($records);

    return [
        'provider'   => 'hubspot',
        'userRef'    => $this->tenantId ?? null,
        'object'     => 'contact',
        'totalSize'  => $totalSize,
        'limit'      => (int)$body['limit'],
        'offset'     => $offset,
        'hasMore'    => (bool)$hasMore,
        'nextOffset' => $hasMore ? (string)$nextAfter : null,
        'records'    => $records,
    ];
}





    private function mapHubSpotTypeToCanonical(array $p): array
    {
        $type      = strtolower((string)($p['type'] ?? 'string'));       // e.g., string, number, datetime, enumeration, bool
        $fieldType = strtolower((string)($p['fieldType'] ?? 'text'));    // e.g., text, textarea, date, select, checkbox, file, calculation
        $canonical = 'string';
        $ops       = ['eq','neq','contains','startsWith','endsWith','in'];

        // Prioritize HubSpot "type", with some tweaks by "fieldType"
        switch ($type) {
            case 'number':
                $canonical = 'number';
                $ops = ['eq','neq','gt','gte','lt','lte','between','in'];
                break;

            case 'datetime':
                $canonical = 'datetime';
                $ops = ['eq','neq','gt','gte','lt','lte','between'];
                break;

            case 'date':
                $canonical = 'date';
                $ops = ['eq','neq','gt','gte','lt','lte','between'];
                break;

            case 'bool':
            case 'boolean':
                $canonical = 'boolean';
                $ops = ['eq','neq'];
                break;

            case 'enumeration':
                $canonical = 'picklist';
                $ops = ['eq','neq','in'];
                break;

            default:
                // string-ish
                $canonical = 'string';
                $ops = ['eq','neq','contains','startsWith','endsWith','in'];
                break;
        }

        // Overrides for common special fields
        $name = strtolower((string)($p['name'] ?? ''));
        if ($name === 'email') {
            $canonical = 'email';
            $ops = ['eq','neq','contains','in'];
        } elseif ($name === 'phone' || $name === 'mobilephone') {
            $canonical = 'phone';
            $ops = ['eq','neq','contains','in'];
        }

        // If hubspot says fieldType is 'date', prefer date/datetime ops
        if ($fieldType === 'date' && $canonical === 'string') {
            $canonical = 'date';
            $ops = ['eq','neq','gt','gte','lt','lte','between'];
        }

        return [$canonical, $ops];
    }
}
