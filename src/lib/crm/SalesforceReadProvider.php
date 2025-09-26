<?php
declare(strict_types=1);

/**
 * Read-only Salesforce provider for ARKON MCP.
 * - Uses get_fresh_token($tenantId) from src/lib/token_client.php
 * - No changes to your existing CRMProviderInterface or SalesforceProvider.
 */

require_once __DIR__ . '/DTO.php';
require_once __DIR__ . '/CRMReadProviderInterface.php';
require_once __DIR__ . '/../token_client.php'; // provides get_fresh_token($tenantId)

final class SalesforceReadProvider implements CRMReadProviderInterface
{
    private string $tenantId;
    private string $apiVersion;

    public function __construct(string $tenantId, string $apiVersion = 'v61.0') {
        $this->tenantId = $tenantId;
        $this->apiVersion = $apiVersion;
    }

    /** ===== Helpers ===== */




private static function mapFilterOps(string $sfType, bool $filterable): array {
    if (!$filterable) return []; // SOQL cannot filter on it
    return match ($sfType) {
        'id'        => ['eq','in'],
        'string', 'textarea', 'phone', 'email', 'url' => ['eq','contains','in'],
        'double', 'currency', 'int', 'percent'       => ['eq','gt','gte','lt','lte','in','between'],
        'date'                                      => ['eq','lt','lte','gt','gte','between'],
        'datetime'                                  => ['eq','lt','lte','gt','gte','between'],
        'picklist', 'multipicklist'                 => ['eq','in'],
        'boolean'                                   => ['eq'],
        default                                     => ['eq'], // safe fallback
    };
}

private static function mapSfTypeToCanonical(string $sfType): string {
    // Your existing types are: id, string, number, date, datetime, picklist
    return match ($sfType) {
        'id'        => 'id',
        'string', 'textarea', 'phone', 'email', 'url', 'encryptedstring' => 'string',
        'double', 'currency', 'int', 'percent'                           => 'number',
        'date'      => 'date',
        'datetime'  => 'datetime',
        'picklist', 'multipicklist' => 'picklist',
        'boolean'   => 'boolean',
        default     => 'string',
    };
}




    private function getToken(): array {
        $t = get_fresh_token($this->tenantId);
        if (!is_array($t) || empty($t['access_token']) || empty($t['instance_url'])) {
            throw new \RuntimeException('Failed to obtain Salesforce token for tenant: ' . $this->tenantId);
        }
        return $t;
    }

    /** @return array{status:int, json: mixed} */
    private function httpGetJson(string $url, array $headers): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 20,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException("HTTP GET failed: $err");
        }
        $json = json_decode($body, true);
        return ['status' => $status, 'json' => $json];
    }

    private static function soqlLike(string $s): string {
        // Basic escaping for SOQL string literals
        return str_replace("'", "\\'", $s);
    }

    private static function collectPhones(array $r): array {
        $out = [];
        $map = [
            'Phone' => 'work',
            'MobilePhone' => 'mobile',
            'HomePhone' => 'home',
            'OtherPhone' => 'other',
            'AssistantPhone' => 'assistant',
        ];
        foreach ($map as $field => $label) {
            if (!empty($r[$field])) $out[] = new Phone((string)$r[$field], $label, $label === 'mobile');
        }
        return $out;
    }

    private static function collectEmails(array $r): array {
        $out = [];
        if (!empty($r['Email'])) $out[] = new Email((string)$r['Email'], 'work', true);
        if (!empty($r['OtherEmail'])) $out[] = new Email((string)$r['OtherEmail'], 'other', false); // present on some orgs
        return $out;
    }

    private static function bestName(array $r): string {
        $first = (string)($r['FirstName'] ?? '');
        $last  = (string)($r['LastName']  ?? '');
        $full  = trim($first . ' ' . $last);
        if ($full === '' && !empty($r['Name'])) return (string)$r['Name'];
        return $full !== '' ? $full : '(no name)';
    }

    private static function mapAddress(array $r): array {
        // Mailing address only for now
        $addr = new Address(
            street: (string)($r['MailingStreet'] ?? null),
            city: (string)($r['MailingCity'] ?? null),
            region: (string)($r['MailingState'] ?? null),
            postalCode: (string)($r['MailingPostalCode'] ?? null),
            country: (string)($r['MailingCountry'] ?? null),
            label: 'mailing'
        );
        // Only include if at least one component exists
        foreach (['street','city','region','postalCode','country'] as $k) {
            if ($addr->$k !== null && $addr->$k !== '') return [$addr];
        }
        return [];
    }

    private static function toIso(?string $sfDateTime): ?string {
        return $sfDateTime ? (new \DateTime($sfDateTime))->format(\DateTime::ATOM) : null;
    }

    /** ===== Interface methods ===== */

    public function getAuthStatus(string $userRef): AuthStatus {
        try {
            $t = $this->getToken();
            // Lightweight probe: hit /limits to verify token; if it fails, we'll catch below.
            $url = rtrim($t['instance_url'], '/') . "/services/data/{$this->apiVersion}/limits";
            $h = ['Authorization: Bearer ' . $t['access_token'], 'Accept: application/json'];
            $this->httpGetJson($url, $h);
            return new AuthStatus(provider: 'salesforce', isConnected: true, connectedAtIso: null, userRef: $userRef);
        } catch (\Throwable $e) {
            return new AuthStatus(provider: 'salesforce', isConnected: false, connectedAtIso: null, userRef: $userRef);
        }
    }

    public function getContactById(string $userRef, string $id): ContactFull {
    $t = $this->getToken();
    $base = rtrim($t['instance_url'], '/');
    $h = ['Authorization: Bearer ' . $t['access_token'], 'Accept: application/json'];

    // Minimal SOQL (no relationship fields) to avoid HTTP 400 quirks
    $fields = [
        'Id','FirstName','LastName','Name',
        'Phone','MobilePhone','HomePhone','OtherPhone','AssistantPhone',
        'Email',
        'MailingStreet','MailingCity','MailingState','MailingPostalCode','MailingCountry',
        'Description','LastActivityDate','CreatedDate','LastModifiedDate',
        'OwnerId','AccountId','Owner.Name','Account.Name'
    ];
    $soql = 'SELECT ' . implode(',', $fields) . " FROM Contact WHERE Id = '" . addslashes($id) . "' LIMIT 1";
    $url = "$base/services/data/{$this->apiVersion}/query?q=" . rawurlencode($soql);
    $res = $this->httpGetJson($url, $h);

    if ($res['status'] < 200 || $res['status'] >= 300) {
        throw new \RuntimeException("Contact fetch failed (HTTP {$res['status']})");
    }

    $json = is_array($res['json']) ? $res['json'] : [];
    $rec = isset($json['records'][0]) && is_array($json['records'][0]) ? $json['records'][0] : null;
    if (!$rec) {
        throw new \RuntimeException("Contact not found: $id");
    }

// Map related records if present (names only; email omitted for now)
$ownerRef = null;
if (!empty($rec['OwnerId'])) {
    $ownerRef = new OwnerRef(
        id: (string)$rec['OwnerId'],
        name: isset($rec['Owner']['Name']) ? (string)$rec['Owner']['Name'] : null,
        email: null
    );
}
$accountName = isset($rec['Account']['Name']) ? (string)$rec['Account']['Name'] : null;

    return new ContactFull(
        id: (string)$rec['Id'],
        displayName: self::bestName($rec),
        firstName: (string)($rec['FirstName'] ?? null),
        lastName: (string)($rec['LastName'] ?? null),
        phones: self::collectPhones($rec),
        emails: self::collectEmails($rec),
        addresses: self::mapAddress($rec),
        accountName: $accountName,
        owner: $ownerRef,
        notes: (string)($rec['Description'] ?? null),
        lastActivityAtIso: self::toIso($rec['LastActivityDate'] ?? null),
        createdAtIso: self::toIso($rec['CreatedDate'] ?? null),
        updatedAtIso: self::toIso($rec['LastModifiedDate'] ?? null),
        provider: 'salesforce',
        custom: []
    );
}

    public function searchContacts(string $userRef, SearchQuery $query): array {
        $t = $this->getToken();
        $base = rtrim($t['instance_url'], '/');
        $h = ['Authorization: Bearer ' . $t['access_token'], 'Accept: application/json'];

        $where = [];

        if ($query->q) {
            $q = self::soqlLike($query->q);
            $where[] = "(Name LIKE '%$q%')";
        }
        if ($query->email) {
            $e = self::soqlLike($query->email);
            $where[] = "(Email LIKE '%$e%')";
        }
        if ($query->phone) {
            $p = preg_replace('/\D+/', '', $query->phone); // digits only
            // Match in any phone field
            $where[] = "(Phone LIKE '%$p%' OR MobilePhone LIKE '%$p%' OR HomePhone LIKE '%$p%' OR OtherPhone LIKE '%$p%' OR AssistantPhone LIKE '%$p%')";
        }

        $fields = "Id,FirstName,LastName,Name,Phone,MobilePhone,Email,LastModifiedDate";
        $soql = "SELECT $fields FROM Contact";
        if ($where) $soql .= " WHERE " . implode(' AND ', $where);
        $soql .= " ORDER BY LastModifiedDate DESC LIMIT " . max(1, $query->limit) . " OFFSET " . max(0, $query->offset);

        $url = "$base/services/data/{$this->apiVersion}/query?q=" . rawurlencode($soql);
        $res = $this->httpGetJson($url, $h);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException("Search failed (HTTP {$res['status']})");
        }
        $rows = [];
        $json = is_array($res['json']) ? $res['json'] : [];
        $recs = is_array(($json['records'] ?? null)) ? $json['records'] : [];

        foreach ($recs as $r) {
            $rows[] = new ContactLite(
                id: (string)$r['Id'],
                displayName: self::bestName($r),
                phones: self::collectPhones($r),
                emails: self::collectEmails($r),
                provider: 'salesforce'
            );
        }
        return $rows;
    }


    // ... existing methods getContactById(), searchContacts() ...

    /** Return supported objects (normalized lower-case names). */
    public function listObjects(string $userRef): array {
        return ['objects' => ['contact','lead','account']];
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
  $obj = strtolower($object);
  $apiName = match ($obj) {
    'contact' => 'Contact',
    'lead'    => 'Lead',
    'account' => 'Account',
    default   => throw new \InvalidArgumentException("Unknown object: $object"),
  };

  // 1) Describe to validate fields + ops
  $desc = $this->describeObjectFields($userRef, $obj);
  $fieldMeta = [];
  foreach ($desc['fields'] as $f) {
    $fieldMeta[$f['api']] = $f; // ['type'=>..., 'filterOps'=>...]
  }

  // 2) SELECT list
  if (!$select || !is_array($select) || count($select) === 0) {
    $select = match ($obj) {
      'contact' => ['Id','FirstName','LastName','Email','Phone','LastModifiedDate'],
      'lead'    => ['Id','FirstName','LastName','Company','Status','LastModifiedDate'],
      'account' => ['Id','Name','Phone','Industry','CreatedDate'],
    };
  }
  // Allow relationship select like 'Account.Name' (pass-through), but validate base field if not dotted
  foreach ($select as $col) {
    if (!is_string($col) || $col === '') throw new \InvalidArgumentException('Invalid select column');
    if (strpos($col, '.') === false && !isset($fieldMeta[$col])) {
      throw new \InvalidArgumentException("Unknown select field: $col");
    }
  }

  // 3) WHERE
  $clauses = [];
  foreach ($where as $i => $cond) {
    if (!is_array($cond)) throw new \InvalidArgumentException("where[$i] must be object");
    $field = (string)($cond['field'] ?? '');
    $op    = (string)($cond['op'] ?? '');
    $val   = $cond['value'] ?? null;

    if ($field === '' || $op === '') throw new \InvalidArgumentException("where[$i] missing field/op");
    if (!isset($fieldMeta[$field])) throw new \InvalidArgumentException("Unknown field: $field");

    $meta = $fieldMeta[$field];
    $type = (string)$meta['type'];
    $allowedOps = $meta['filterOps'] ?? [];
    if (!in_array($op, $allowedOps, true)) {
      throw new \InvalidArgumentException("Operator not allowed for $field: $op");
    }

    // Build a safe fragment
    $fragment = $this->soqlFragment($field, $type, $op, $val);
    $clauses[] = $fragment;
  }

  $whereSql = $clauses ? (' WHERE ' . implode(' AND ', $clauses)) : '';

  // 4) ORDER BY
  $orderSql = '';
  if ($orderBy && isset($orderBy['field'])) {
    $f = (string)$orderBy['field'];
    $dir = strtoupper((string)($orderBy['dir'] ?? 'ASC'));
    if (!isset($fieldMeta[$f])) throw new \InvalidArgumentException("Unknown orderBy field: $f");
    if (!in_array($dir, ['ASC','DESC'], true)) $dir = 'ASC';
    $orderSql = " ORDER BY $f $dir";
  }

  // 5) Run SOQL
  $t = $this->getToken();
  $base = rtrim($t['instance_url'], '/');
  $h = ['Authorization: Bearer ' . $t['access_token'], 'Accept: application/json'];

  $soql = 'SELECT ' . implode(',', $select) . " FROM $apiName" . $whereSql . $orderSql . " LIMIT $limit OFFSET $offset";
  $url = "$base/services/data/{$this->apiVersion}/query?q=" . rawurlencode($soql);
  $res = $this->httpGetJson($url, $h);
  if ($res['status'] < 200 || $res['status'] >= 300) {
    throw new \RuntimeException("Query failed (HTTP {$res['status']})");
  }

// ... inside SalesforceReadProvider::queryObjectRecords(...)

  $records = [];
  $data = is_array($res['json']) ? $res['json'] : [];
  foreach ((array)($data['records'] ?? []) as $r) {
    $row = [];
    foreach ($select as $col) {
      $row[$col] = $this->extractField($r, $col);
    }
    $records[] = $row;
  }

  $totalSize = isset($data['totalSize']) ? (int)$data['totalSize'] : null;

  return [
    'records'   => $records,
    'totalSize' => $totalSize,
  ];
}

/** Build a safe SOQL fragment for one condition */
private function soqlFragment(string $field, string $type, string $op, $val): string {
  // Normalize op ? SOQL
  return match ($op) {
    'eq'       => "$field = " . $this->soqlValue($type, $val),
    'contains' => "$field LIKE " . $this->soqlLikeValue($type, $val),
    'gt'       => "$field > "  . $this->soqlValue($type, $val),
    'gte'      => "$field >= " . $this->soqlValue($type, $val),
    'lt'       => "$field < "  . $this->soqlValue($type, $val),
    'lte'      => "$field <= " . $this->soqlValue($type, $val),
    'between'  => $this->soqlBetween($field, $type, $val),
    'in'       => $this->soqlIn($field, $type, $val),
    default    => throw new \InvalidArgumentException("Unsupported op: $op"),
  };
}

private function soqlValue(string $type, $val): string {
  if ($val === null) return 'NULL';
  switch ($type) {
    case 'number':
      if (!is_numeric($val)) throw new \InvalidArgumentException('Number expected');
      return (string)+$val;
    case 'boolean':
      return ($val ? 'TRUE' : 'FALSE');
    case 'date':
      // Accept YYYY-MM-DD
      if (!is_string($val) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) throw new \InvalidArgumentException('date YYYY-MM-DD expected');
      return "'$val'";
    case 'datetime':
      // Accept ISO 8601, convert to SFDC UTC Z
      if (!is_string($val)) throw new \InvalidArgumentException('datetime string expected');
      $dt = new \DateTime($val);
      $dt->setTimezone(new \DateTimeZone('UTC'));
      return "'" . $dt->format('Y-m-d\TH:i:s\Z') . "'";
    case 'id':
    case 'picklist':
    case 'string':
    default:
      $s = (string)$val;
      return "'" . str_replace("'", "\\'", $s) . "'";
  }
}

private function soqlLikeValue(string $type, $val): string {
  $s = (string)$val;
  // Escape % and _ for LIKE
  $s = str_replace(['%','_'], ['\%','\_'], $s);
  return "'" . '%' . str_replace("'", "\\'", $s) . '%' . "'";
}

private function soqlBetween(string $field, string $type, $val): string {
  if (!is_array($val) || count($val) !== 2) throw new \InvalidArgumentException('between expects [low, high]');
  $low  = $this->soqlValue($type, $val[0]);
  $high = $this->soqlValue($type, $val[1]);
  return "($field >= $low AND $field <= $high)";
}

private function soqlIn(string $field, string $type, $val): string {
  if (!is_array($val) || count($val) === 0) throw new \InvalidArgumentException('in expects non-empty array');
  $items = array_map(fn($v) => $this->soqlValue($type, $v), $val);
  return "$field IN (" . implode(',', $items) . ")";
}

/** Extract dotted field like "Account.Name" or simple "Email" */
private function extractField(array $rec, string $key) {
  if (strpos($key, '.') === false) {
    return $rec[$key] ?? null;
  }
  $parts = explode('.', $key);
  $cur = $rec;
  foreach ($parts as $p) {
    if (!is_array($cur) || !array_key_exists($p, $cur)) return null;
    $cur = $cur[$p];
  }
  return $cur;
}






    /** Return normalized field metadata for an object. */
public function describeObjectFields(string $userRef, string $object): array {
    $object = strtolower($object);

    // Normalize to proper SF object API name
    $objectApi = match ($object) {
        'contact' => 'Contact',
        'lead'    => 'Lead',
        'account' => 'Account',
        default   => throw new \InvalidArgumentException('Unknown object: '.$object)
    };

    // Per-tenant cache key (object + API version matter)
    $cacheKey = "sf:{$this->tenantId}:{$this->apiVersion}:describe:$objectApi";
    if (function_exists('apcu_fetch')) {
        $cached = apcu_fetch($cacheKey, $ok);
        if ($ok && is_array($cached)) {
            return $cached;
        }
    }

    // Live call
    $t = $this->getToken();
    $base = rtrim($t['instance_url'], '/');
    $h = ['Authorization: Bearer ' . $t['access_token'], 'Accept: application/json'];

    $url = "$base/services/data/{$this->apiVersion}/sobjects/$objectApi/describe";
    $res = $this->httpGetJson($url, $h);
    if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($res['json'])) {
        throw new \RuntimeException("Describe failed for $objectApi (HTTP {$res['status']})");
    }

    $json = $res['json'];
    $sfFields = is_array($json['fields'] ?? null) ? $json['fields'] : [];

    // Canonical map (keep your earlier choices; adjust as you like)
    $canonical = match ($object) {
        'contact' => [
            'id' => 'Id', 'firstName' => 'FirstName', 'lastName' => 'LastName',
            'email' => 'Email', 'phone' => 'Phone', 'accountName' => 'Account.Name',
        ],
        'lead' => [
            'id' => 'Id', 'firstName' => 'FirstName', 'lastName' => 'LastName',
            'email' => 'Email', 'phone' => 'Phone', 'accountName' => 'Company',
        ],
        'account' => [
            'id' => 'Id', 'accountName' => 'Name', 'phone' => 'Phone',
        ],
    };

    $fields = [];
    foreach ($sfFields as $f) {
        // Skip hidden or unsupported fields as you see fit
        $name       = (string)($f['name'] ?? '');
        $label      = (string)($f['label'] ?? $name);
        $sfType     = (string)($f['type'] ?? 'string');
        $filterable = (bool)($f['filterable'] ?? true);

        if ($name === '') continue;

        $type = self::mapSfTypeToCanonical($sfType);
        $entry = [
            'api'       => $name,
            'label'     => $label,
            'type'      => $type,
            'filterOps' => self::mapFilterOps($type, $filterable),
        ];

        // Picklists: include active values
        if ($type === 'picklist' && !empty($f['picklistValues']) && is_array($f['picklistValues'])) {
            $vals = [];
            foreach ($f['picklistValues'] as $pv) {
                if (!empty($pv['active'])) {
                    $vals[] = (string)$pv['label'] ?: (string)$pv['value'];
                }
            }
            if ($vals) $entry['values'] = $vals;
        }

        $fields[] = $entry;
    }

    $out = [
        'provider'  => 'salesforce',
        'userRef'   => $userRef,
        'object'    => $object,
        'canonical' => $canonical,
        'fields'    => $fields,
    ];

    // Cache for 10 minutes
    if (function_exists('apcu_store')) {
        apcu_store($cacheKey, $out, 600);
    }

    return $out;
}

    /** Lightweight search across field api/label for a given object. */
    public function searchObjectFields(string $userRef, string $object, string $q): array {
        $desc = $this->describeObjectFields($userRef, $object);
        $q = mb_strtolower(trim($q));
        if ($q === '') {
            return ['provider'=>'salesforce','userRef'=>$userRef,'object'=>$object,'matches'=>[]];
        }
        $matches = [];
        foreach ($desc['fields'] as $f) {
            $hay = mb_strtolower(($f['api'] ?? '') . ' ' . ($f['label'] ?? ''));
            if (strpos($hay, $q) !== false) {
                $matches[] = ['api'=>$f['api'], 'label'=>$f['label'], 'type'=>$f['type']];
            }
        }
        return ['provider'=>'salesforce','userRef'=>$userRef,'object'=>$object,'matches'=>$matches];
    }
}

