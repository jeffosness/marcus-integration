<?php
declare(strict_types=1);
/**
 * Minimal MCP Streamable HTTP adapter for Marcus MCP
 * Path: /var/www/html/mcp/stream.php  (served at https://oauth.phoneburner.biz/mcp/stream.php)
 *
 * Implements the MCP "Streamable HTTP" transport (2025-03-26):
 *  - POST accepts JSON-RPC messages and replies via text/event-stream (SSE)
 *  - GET opens a passive SSE stream for notifications (optional)
 *
 * Auth:
 *  - Authorization: Bearer <TOKEN> (preferred) or X-Internal-Auth
 *  - If ALLOW_DEV_NOAUTH=1 and header missing, allow during development
 */

header_remove('X-Powered-By');

$ENV_SECRET       = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
$ALLOW_DEV_NOAUTH = getenv('ALLOW_DEV_NOAUTH') === '1';
$DEFAULT_USER     = getenv('MARCUS_DEFAULT_USER') ?: 'marcus-user-demo';
$BASE_URL         = rtrim(
  getenv('MARCUS_MCP_BASE_URL')
  ?: (($_SERVER['REQUEST_SCHEME'] ?? 'https').'://'.($_SERVER['HTTP_HOST'] ?? 'oauth.phoneburner.biz').'/mcp/index.php'),
  '/'
);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// -------------------- Auth --------------------
function get_auth_token(): ?string {
  $h = fn(string $k) => $_SERVER[$k] ?? null;
  $bearer = $h('HTTP_AUTHORIZATION') ?: $h('Authorization');
  if ($bearer && stripos($bearer, 'Bearer ') === 0) return trim(substr($bearer, 7));
  $x = $h('HTTP_X_INTERNAL_AUTH') ?: $h('X-Internal-Auth');
  return $x ?: null;
}

$token = get_auth_token();
if (!$token && !$ALLOW_DEV_NOAUTH) {
  http_response_code(401);
  header('Content-Type: application/json');
  echo json_encode(['error' => 'Unauthorized']);
  exit;
}
if ($token && $ENV_SECRET && !hash_equals($ENV_SECRET, $token)) {
  http_response_code(401);
  header('Content-Type: application/json');
  echo json_encode(['error' => 'Unauthorized']);
  exit;
}

// -------------------- SSE helpers --------------------
function sse_headers(string $sessionId): void {
  header('Content-Type: text/event-stream');
  header('Cache-Control: no-cache');
  header('Connection: keep-alive');
  header('Mcp-Session-Id: ' . $sessionId);
  header('X-Accel-Buffering: no'); // helps when behind nginx
}
function sse_send($payload, ?int $id = null, ?string $event = null): void {
  if ($event) echo "event: {$event}\n";
  if ($id !== null) echo "id: {$id}\n";
  $json = json_encode($payload, JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
  echo 'data: ' . $json . "\n\n";
  @ob_flush(); @flush();
}
function json_ok($payload, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json');
  echo json_encode($payload);
}

// -------------------- Tool catalog --------------------
function tool_catalog(): array {
  return [
    // Connector-required tools
[
  'name' => 'search',
  'description' => 'Search Contacts, Leads, and Accounts. Supports qualifiers: object:contact|lead|account and field:value (e.g., Title:"VP", MailingStreet:"Pine", contact.LastName:Minor). Note: filtering on long text/rich text fields (e.g., Description) is not supported by SOQL in this adapter; a best-effort fallback currently exists for Contact.Description only.',
  'inputSchema' => [
    'type' => 'object',
    'properties' => [ 'query' => ['type' => 'string'] ],
    'required' => ['query']
  ]
],
    [
      'name' => 'fetch',
      'description' => 'Fetch a single record (contact/lead/account) by id. Accepts "object:SFID" or just SFID.',
      'inputSchema' => [
        'type' => 'object',
        'properties' => [ 'id' => ['type' => 'string'] ],
        'required' => ['id']
      ]
    ],

    // Existing tools



[
  'name' => 'searchObjectFields',
  'description' => 'Search field names and labels for a specific sObject.',
  'inputSchema' => [
    'type' => 'object',
    'properties' => [
      'user'   => ['type' => 'string'],
      'object' => ['type' => 'string','enum' => ['contact','lead','account','task']],
      'q'      => ['type' => 'string']
    ],
    'required' => ['user','object','q']
  ]
],



    ['name'=>'bootstrap','description'=>'Initialize Salesforce bootstrap and (optionally) include describes.',
      'inputSchema'=>['type'=>'object','properties'=>[
        'user'=>['type'=>'string'],
        'describe'=>['type'=>'string','description'=>"Comma-separated objects (e.g., 'task')"],
        'expand'=>['type'=>'string','enum'=>['describes']]
      ],'required'=>['user']]
    ],
    ['name'=>'listObjects','description'=>'List available sObjects for the user.',
      'inputSchema'=>['type'=>'object','properties'=>['user'=>['type'=>'string']],'required'=>['user']]
    ],
    ['name'=>'describeObjectFields','description'=>'Describe fields for a specific sObject.',
      'inputSchema'=>['type'=>'object','properties'=>[
        'user'=>['type'=>'string'],'object'=>['type'=>'string','enum'=>['contact','lead','account','task']]
      ],'required'=>['user','object']]
    ],
    ['name'=>'queryObjects','description'=>'Query any Salesforce object with validated fields and operators. Note: long/rich text fields usually do not allow text operators (contains/like); backend may return "Operator not allowed".',
      'inputSchema'=>['type'=>'object','properties'=>[
        'user'=>['type'=>'string'],'object'=>['type'=>'string','enum'=>['contact','lead','account','task']],
        'select'=>['type'=>'array','items'=>['type'=>'string']],
        'where'=>['type'=>'array','items'=>['type'=>'object','properties'=>[
          'field'=>['type'=>'string'],
          'op'=>['type'=>'string','enum'=>['eq','ne','lt','lte','gt','gte','like','contains','starts_with','ends_with','in','not_in','between','is_null','is_not_null']],
          'value'=>['oneOf'=>[['type'=>'string'],['type'=>'number'],['type'=>'boolean'],['type'=>'array','items'=>['type'=>'string']]]]
        ],'required'=>['field','op']]],
        'orderBy'=>['type'=>'array','items'=>['type'=>'object','properties'=>[
          'field'=>['type'=>'string'],'dir'=>['type'=>'string','enum'=>['ASC','DESC'],'default'=>'ASC']
        ], 'required'=>['field']]],
        'limit'=>['type'=>'integer','minimum'=>1,'maximum'=>200,'default'=>50],
        'offset'=>['type'=>'integer','minimum'=>0,'default'=>0]
      ],'required'=>['user','object']]
    ],
    ['name'=>'getContactById','description'=>'Fetch a contact by Id.',
      'inputSchema'=>['type'=>'object','properties'=>['user'=>['type'=>'string'],'id'=>['type'=>'string']],'required'=>['user','id']]
    ],
    ['name'=>'createActivity','description'=>'Create a Salesforce Task (call activity).',
      'inputSchema'=>['type'=>'object','properties'=>[
        'user'=>['type'=>'string'],'who_id'=>['type'=>'string'],'what_id'=>['type'=>'string'],
        'subject'=>['type'=>'string'],'status'=>['type'=>'string'],'activity_date'=>['type'=>'string'],
        'call_type'=>['type'=>'string'],'call_disposition'=>['type'=>'string'],
        'call_duration'=>['type'=>'integer'],'description'=>['type'=>'string'],'called_number'=>['type'=>'string']
      ],'required'=>['user','who_id']]
    ],
  ];
}

// -------------------- HTTP helpers --------------------
function http_get_json(string $url, array $headers = []): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers)
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err  = curl_error($ch);
  curl_close($ch);
  if ($body === false) return ['_httpCode'=>$code, '_error'=>$err];
  $json = json_decode($body, true);
  return is_array($json) ? $json : ['_httpCode'=>$code, '_raw'=>$body];
}
function http_post_json(string $url, array $payload, array $headers = []): array {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => array_merge(['Accept: application/json','Content-Type: application/json'], $headers),
    CURLOPT_POSTFIELDS => json_encode($payload)
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err  = curl_error($ch);
  curl_close($ch);
  if ($body === false) return ['_httpCode'=>$code, '_error'=>$err];
  $json = json_decode($body, true);
  return is_array($json) ? $json : ['_httpCode'=>$code, '_raw'=>$body];
}

// -------------------- Search helpers --------------------
// Discover text-like fields for an object (cached), prefer 'contains', fallback 'like'
function mcp_get_searchable_text_fields(string $user, string $object, string $baseUrl, array $headers): array {
  static $cache = [];
  $key = strtolower("$user:$object");
  if (isset($cache[$key])) return $cache[$key];

  $qs   = http_build_query(['user' => $user]);
  $desc = http_get_json("{$baseUrl}/providers/salesforce/objects/{$object}/fields?{$qs}", $headers);

  $fields = [];
  if (!empty($desc['fields']) && is_array($desc['fields'])) {
    foreach ($desc['fields'] as $f) {
      $name = $f['name'] ?? null;
      $type = strtolower($f['type'] ?? '');
      $ops  = $f['ops'] ?? ($f['allowedOps'] ?? null);
      $isTextLike = in_array($type, [
        'string','email','phone','url','textarea','picklist','multipicklist','reference'
      ], true);
      if (!$name || !$isTextLike) continue;

      $op = 'contains';
      if (is_array($ops) && !in_array('contains', $ops, true)) {
        if (in_array('like', $ops, true)) $op = 'like'; else continue;
      }
      $fields[] = ['field' => $name, 'op' => $op];
    }
  }

  // Fallbacks if describe missing
  if (!$fields) {
    $fallback = [
      'contact' => ['LastName','FirstName','Title','Email','Phone','MobilePhone','OtherPhone','Department','MailingStreet','MailingCity','MailingState','MailingPostalCode'],
      'lead'    => ['LastName','FirstName','Company','Title','Email','Phone','Street','City','State','PostalCode'],
      'account' => ['Name','Phone','Website','BillingStreet','BillingCity','BillingState','BillingPostalCode'],
    ];
    foreach ($fallback[strtolower($object)] ?? [] as $n) $fields[] = ['field'=>$n, 'op'=>'contains'];
  }

  $cache[$key] = array_slice($fields, 0, 20);
  return $cache[$key];
}

// Parse qualifiers like field:value and object:contact|lead|account
function mcp_parse_qualified_terms(string $q): array {
  $filters = [];
  $objects = [];
  $free    = [];

  $pattern = '/(?P<field>[A-Za-z_][A-Za-z0-9_\.]*)\s*:\s*(?P<val>"[^"]+"|\'[^\']+\'|[^"\':\s][^\s]*)/u';
  $used = [];
  if (preg_match_all($pattern, $q, $m, PREG_OFFSET_CAPTURE)) {
    for ($i=0; $i<count($m[0]); $i++) {
      $raw       = $m[0][$i][0];
      $pos       = $m[0][$i][1];
      $fieldRaw  = $m['field'][$i][0];     // PRESERVE ORIGINAL CASE
      $fieldLow  = strtolower($fieldRaw);  // use only for comparisons
      $val       = $m['val'][$i][0];
      if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) $val = substr($val, 1, -1);

      if ($fieldLow === 'object' || $fieldLow === 'type') {
        foreach (preg_split('/[, ]+/', strtolower($val)) as $o) {
          if (in_array($o, ['contact','lead','account'], true)) $objects[$o] = true;
        }
      } else {
        $filters[] = ['field' => $fieldRaw, 'value' => $val, 'raw' => $raw];
      }
      $used[] = [$pos, $pos + strlen($raw)];
    }
  }

  // Remaining free text
  $remain = '';
  $last = 0;
  foreach ($used as [$a,$b]) {
    if ($a > $last) $remain .= substr($q, $last, $a - $last) . ' ';
    $last = $b;
  }
  if ($last < strlen($q)) $remain .= substr($q, $last);
  foreach (preg_split('/\s+/', trim($remain)) as $tok) if ($tok !== '') $free[] = $tok;

  return ['filters' => $filters, 'objects' => array_keys($objects), 'free' => $free];
}


// Build a friendly title per object
function mcp_build_title(string $object, array $r): string {
  $o = strtolower($object);
  if ($o === 'contact') {
    $t = trim(($r['FirstName'] ?? '').' '.($r['LastName'] ?? ''));
    return $t !== '' ? $t : ($r['Name'] ?? ('Contact '.$r['Id']));
  }
  if ($o === 'lead') {
    $name = trim(($r['FirstName'] ?? '').' '.($r['LastName'] ?? ''));
    if ($name === '') $name = 'Lead '.$r['Id'];
    $co = $r['Company'] ?? '';
    return $co ? "$name — $co" : $name;
  }
  return $r['Name'] ?? ('Account '.$r['Id']);
}


// Map compound/address qualifiers to real text fields
function mcp_field_aliases(string $object, string $field): array {
  $o = strtolower($object);
  $f = strtolower($field);

  if ($o === 'contact') {
    if ($f === 'mailingaddress' || $f === 'address') {
      return ['MailingStreet','MailingCity','MailingState','MailingPostalCode','MailingCountry'];
    }
  } elseif ($o === 'lead') {
    if ($f === 'address' || $f === 'mailingaddress') {
      return ['Street','City','State','PostalCode','Country'];
    }
  } elseif ($o === 'account') {
    if ($f === 'billingaddress' || $f === 'address') {
      return ['BillingStreet','BillingCity','BillingState','BillingPostalCode','BillingCountry'];
    }
    if ($f === 'shippingaddress') {
      return ['ShippingStreet','ShippingCity','ShippingState','ShippingPostalCode','ShippingCountry'];
    }
  }
  // default: no aliasing
  return [$field];
}

// Ensure LIKE values are wildcarded
function mcp_likeify(string $op, string $val): string {
  if ($op === 'like') {
    if (strpos($val, '%') === false && strpos($val, '_') === false) {
      return "%{$val}%";
    }
  }
  return $val;
}


// Return the allowed ops for a specific field (cached)
function mcp_get_field_ops(string $user, string $object, string $field, string $baseUrl, array $headers): array {
  static $cache = [];
  $key = strtolower("$user:$object:$field");
  if (isset($cache[$key])) return $cache[$key];
  $qs   = http_build_query(['user' => $user]);
  $desc = http_get_json("{$baseUrl}/providers/salesforce/objects/{$object}/fields?{$qs}", $headers);
  $ops  = [];
  foreach (($desc['fields'] ?? []) as $f) {
    if (strcasecmp($f['name'] ?? '', $field) === 0) {
      $ops = $f['ops'] ?? ($f['allowedOps'] ?? []);
      break;
    }
  }
  return $cache[$key] = is_array($ops) ? $ops : [];
}
function mcp_is_op_allowed(string $user, string $object, string $field, string $op, string $baseUrl, array $headers): bool {
  $ops = mcp_get_field_ops($user, $object, $field, $baseUrl, $headers);
  if (!$ops) return ($op === 'contains');           // optimistic default when Describe doesn't list ops
  return in_array($op, $ops, true);
}



// Try a single-field query, with contains?like fallback (+wildcards)
function mcp_try_query(string $baseUrl, array $headers, string $user, string $object, array $select, string $field, string $op, string $val): array {
  $qs = http_build_query(['user' => $user]);

  // Figure out what is actually allowed on this field
  $containsAllowed = mcp_is_op_allowed($user, $object, $field, 'contains', $baseUrl, $headers);
  $likeAllowed     = mcp_is_op_allowed($user, $object, $field, 'like',     $baseUrl, $headers);
  $startsAllowed   = mcp_is_op_allowed($user, $object, $field, 'starts_with', $baseUrl, $headers);
  $endsAllowed     = mcp_is_op_allowed($user, $object, $field, 'ends_with',   $baseUrl, $headers);

  // Try order:
  //   contains (value) ? contains (ucfirst) ? contains (lower)
  //   like (%value%)   [ONLY if allowed]
  //   starts_with / ends_with (as last-ditch if allowed)
  $attempts = [];
  if ($containsAllowed) {
    $attempts[] = ['op'=>'contains','value'=>$val];
    $u = ucfirst($val);
    if ($u !== $val) $attempts[] = ['op'=>'contains','value'=>$u];
    $l = strtolower($val);
    if ($l !== $val) $attempts[] = ['op'=>'contains','value'=>$l];
  }
  if ($likeAllowed) {
    $attempts[] = ['op'=>'like','value'=>mcp_likeify('like', $val)];
  }
  if ($startsAllowed) $attempts[] = ['op'=>'starts_with','value'=>$val];
  if ($endsAllowed)   $attempts[] = ['op'=>'ends_with',  'value'=>$val];

  $lastErr = null;
  foreach ($attempts as $a) {
    $payload = [
      'object' => $object,
      'select' => $select,
      'where'  => [[ 'field'=>$field, 'op'=>$a['op'], 'value'=>$a['value'] ]],
      'limit'  => 10
    ];
    $resp = http_post_json("{$baseUrl}/providers/salesforce/query?{$qs}", $payload, $headers);

    if (!empty($resp['records']) && is_array($resp['records'])) {
      return $resp; // success
    }
    if (isset($resp['error'])) {
      $lastErr = $resp; // keep but keep trying other legal ops
    }
  }

  // Return "empty set" if no success, or last error if nothing else
  return $lastErr ?: ['records' => []];
}


// Map a case-insensitive field name to the API-cased name from /objects/{object}/fields
function mcp_canonicalize_field_name(string $user, string $object, string $field, string $baseUrl, array $headers): ?string {
  $qs = http_build_query(['user'=>$user]);
  $desc = http_get_json("{$baseUrl}/providers/salesforce/objects/{$object}/fields?{$qs}", $headers);
  if (empty($desc['fields']) || !is_array($desc['fields'])) return null;
  $want = strtolower($field);
  foreach ($desc['fields'] as $f) {
    $name = $f['name'] ?? null;
    if ($name && strtolower($name) === $want) return $name; // return API-cased match
  }
  return null;
}



// SOSL-based fallback: find contacts where Description contains $term
function mcp_contact_search_description_contains(string $user, string $term, string $baseUrl, array $headers): array {
  $out = [];
  $qs  = http_build_query(['user'=>$user, 'q'=>$term, 'limit'=>20]);
  $legacy = http_get_json("{$baseUrl}/providers/salesforce/contacts/search?{$qs}", $headers);

  if (!empty($legacy['records']) && is_array($legacy['records'])) {
    foreach ($legacy['records'] as $r) {
      $id = $r['Id'] ?? null; if (!$id) continue;

      // ensure we have Description; fetch detail if the search result didn’t include it
      $desc = $r['Description'] ?? null;
      if ($desc === null) {
        $detail = http_get_json("{$baseUrl}/providers/salesforce/contacts/{$id}?" . http_build_query(['user'=>$user]), $headers);
        $desc   = $detail['Description'] ?? '';
        if (is_array($detail)) $r = array_merge($r, $detail);
      }

      if ($desc !== '' && stripos($desc, $term) !== false) {
        $out[] = $r;
        if (count($out) >= 10) break;
      }
    }
  }
  return $out;
}


// Scan a recent slice of Contacts (no WHERE) and post-filter by Description substring.
// Limits to 200 most recently modified to keep it cheap.
function mcp_contact_scan_description_contains(string $user, string $term, string $baseUrl, array $headers): array {
  $out = [];
  $qs  = http_build_query(['user'=>$user]);
  $payload = [
    'object'  => 'contact',
    'select'  => ['Id','FirstName','LastName','Description','LastModifiedDate'],
    'orderBy' => [['field'=>'LastModifiedDate','dir'=>'DESC']],
    'limit'   => 200,
    'offset'  => 0
  ];
  $resp = http_post_json("{$baseUrl}/providers/salesforce/query?{$qs}", $payload, $headers);
  foreach (($resp['records'] ?? []) as $r) {
    $desc = (string)($r['Description'] ?? '');
    if ($desc !== '' && stripos($desc, $term) !== false) {
      $out[] = $r;
      if (count($out) >= 10) break;
    }
  }
  return $out;
}

// Unified "find contacts by Description contains" that tries SOSL first, then scan.
function mcp_contact_find_by_description_contains(string $user, string $term, string $baseUrl, array $headers): array {
  // 1) Try SOSL-style legacy search (if it covers Description in your org)
  $hits = mcp_contact_search_description_contains($user, $term, $baseUrl, $headers);
  if (!empty($hits)) return $hits;

  // 2) Fallback: scan recent slice from /query and post-filter
  return mcp_contact_scan_description_contains($user, $term, $baseUrl, $headers);
}





// Core search (Contacts, Leads, Accounts)
function mcp_search_any(string $user, string $q, array $objects, string $baseUrl, array $headers): array {
  $q = trim($q);
  if ($q === '') return ['results' => []];

  $parsed   = mcp_parse_qualified_terms($q);
  $filters  = $parsed['filters'];
  $free     = $parsed['free'];
  $objPref  = $parsed['objects'];

  $searchObjs = $objPref ? $objPref : ( $objects ?: ['contact','lead','account'] );

  $selectByObj = [
    'contact' => ["Id","FirstName","LastName","Title","Email","Phone","LastModifiedDate"],
    'lead'    => ["Id","FirstName","LastName","Company","Title","Email","Phone","LastModifiedDate"],
    'account' => ["Id","Name","Phone","Website","LastModifiedDate"],
  ];

  $seen = [];
  $out  = [];

  foreach ($searchObjs as $object) {
    $object = strtolower($object);
    if (!isset($selectByObj[$object])) continue;

    $select     = $selectByObj[$object];
    $textFields = mcp_get_searchable_text_fields($user, $object, $baseUrl, $headers);
    $qs         = http_build_query(['user' => $user]);

    // 1) Qualified field filters first
foreach ($filters as $f) {
  $fieldInput = $f['field'];  // keep user-provided case
  $val        = $f['value'];

  // allow qualifiers like contact.LastName
  if (strpos($fieldInput, '.') !== false) {
    [$prefix, $fnameRaw] = explode('.', $fieldInput, 2);
    if (strtolower($prefix) !== $object) continue;
    $fieldInput = $fnameRaw;
  }

  // expand compound/address aliases first
  $aliases = mcp_field_aliases($object, $fieldInput);

  // if no aliasing happened, normalize to API-cased field from Describe
  if ($aliases === [$fieldInput]) {
    $canon = mcp_canonicalize_field_name($user, $object, $fieldInput, $baseUrl, $headers);
    $aliases = [$canon ?: $fieldInput];
  }

  foreach ($aliases as $tfield) {
    $resp = mcp_try_query($baseUrl, $headers, $user, $object, $select, $tfield, 'contains', $val);

    if (!empty($resp['records']) && is_array($resp['records'])) {
      foreach ($resp['records'] as $r) {
        $id = $r['Id'] ?? null; if (!$id || isset($seen[$id])) continue;
        $seen[$id] = true;
        $title = mcp_build_title($object, $r);
        $out[] = [
          'id'    => "$object:$id",
          'title' => $title,
          'url'   => "https://oauth.phoneburner.biz/mcp/index.php/providers/salesforce/objects/{$object}/fields"
        ];
        if (count($out) >= 10) break 3;
      }
    }
  }
}
 // end foreach filters


// 1b) Fallback for non-filterable Description on contacts (SOSL ? scan)
if (count($out) < 10 && $object === 'contact') {
  foreach ($filters as $f) {
    $fieldInput = $f['field'];
    $val        = $f['value'];

    // allow contact.Description
    if (strpos($fieldInput, '.') !== false) {
      [$prefix, $fname] = explode('.', $fieldInput, 2);
      if (strtolower($prefix) !== $object) continue;
      $fieldInput = $fname;
    }

    if (strcasecmp($fieldInput, 'Description') === 0) {
      $matches = mcp_contact_find_by_description_contains($user, $val, $baseUrl, $headers);
      if ($matches) {
        foreach ($matches as $r) {
          $id = $r['Id'] ?? null; if (!$id || isset($seen[$id])) continue;
          $seen[$id] = true;
          $out[] = [
            'id'    => "contact:$id",
            'title' => mcp_build_title('contact', $r),
            'url'   => "{$baseUrl}/providers/salesforce/contacts/{$id}?user={$user}",
          ];
          if (count($out) >= 10) break 2;
        }
      }
    }
  }
}



// 2) Free tokens across text-like fields
if (count($out) < 10 && $free) {
  foreach ($free as $term) {
    foreach ($textFields as $sf) {
      $resp = mcp_try_query(
        $baseUrl, $headers, $user, $object, $select, $sf['field'], $sf['op'], $term
      );

      if (!empty($resp['records']) && is_array($resp['records'])) {
        foreach ($resp['records'] as $r) {
          $id = $r['Id'] ?? null; if (!$id || isset($seen[$id])) continue;
          $seen[$id] = true;
          $title = mcp_build_title($object, $r);
          $out[] = [
            'id'    => "$object:$id",
            'title' => $title,
            'url'   => "https://oauth.phoneburner.biz/mcp/index.php/providers/salesforce/objects/{$object}/fields"
          ];
          if (count($out) >= 10) break 3;
        }
      }
    }
  }
}  // closes the IF
}  // closes foreach ($searchObjs as $object)
// end foreach objects

  // 3) Fallback: legacy contacts search if contacts were in-scope and nothing found
  if (count($out) === 0 && in_array('contact', $searchObjs, true)) {
    $qs = http_build_query(['user'=>$user, 'q'=>$q, 'limit'=>10]);
    $legacy = http_get_json("{$baseUrl}/providers/salesforce/contacts/search?{$qs}", $headers);
    if (!empty($legacy['records']) && is_array($legacy['records'])) {
      foreach ($legacy['records'] as $r) {
        $id = $r['Id'] ?? null; if (!$id || isset($seen[$id])) continue;
        $seen[$id] = true;
        $title = mcp_build_title('contact', $r);
        $out[] = [
          'id'    => "contact:$id",
          'title' => $title,
          'url'   => "https://oauth.phoneburner.biz/mcp/index.php/providers/salesforce/contacts/{$id}?user={$user}"
        ];
        if (count($out) >= 10) break;
      }
    }
  }

  return ['results' => $out];
}

// Backwards shim (if anything in the future calls it)
function mcp_search_contacts(string $user, string $q, string $baseUrl, array $headers): array {
  return mcp_search_any($user, $q, ['contact'], $baseUrl, $headers);
}

// -------------------- Tool dispatcher --------------------
function call_tool(string $name, $args, string $baseUrl, ?string $token): array {
  $h = [];
  $forwardToken = $token ?: (getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '');
  if ($forwardToken) $h[] = 'X-Internal-Auth: ' . $forwardToken;

  switch ($name) {
    // Connector-required tools
    case 'search': {
      $query = is_string($args) ? $args : ($args['query'] ?? '');
      $user  = getenv('MARCUS_DEFAULT_USER') ?: 'marcus-user-demo';
      return mcp_search_any($user, $query, ['contact','lead','account'], $baseUrl, $h);
    }
    case 'fetch': {
      $raw  = is_string($args) ? $args : ($args['id'] ?? '');
      $user = getenv('MARCUS_DEFAULT_USER') ?: 'marcus-user-demo';

      $object = null; $id = $raw;
      if (strpos($raw, ':') !== false) {
        [$object, $id] = explode(':', $raw, 2);
        $object = strtolower($object);
      } else {
        $p = substr($raw, 0, 3);
        $object = ($p==='003')?'contact' : (($p==='00Q')?'lead' : (($p==='001')?'account' : 'contact'));
      }

      $qs = http_build_query(['user'=>$user]);

      if ($object === 'contact') {
        $rec = http_get_json("{$baseUrl}/providers/salesforce/contacts/{$id}?{$qs}", $h);
      } else {
        $select = ($object==='lead')
          ? ["Id","FirstName","LastName","Company","Title","Email","Phone"]
          : ["Id","Name","Phone","Website"]; // account
        $resp = http_post_json("{$baseUrl}/providers/salesforce/query?{$qs}", [
          'object'=>$object,'select'=>$select,'where'=>[[ 'field'=>'Id', 'op'=>'eq', 'value'=>$id ]],'limit'=>1
        ], $h);
        $rec = (!empty($resp['records'][0])) ? $resp['records'][0] : ['_httpCode'=>404,'error'=>'not_found'];
      }

      if (isset($rec['_httpCode']) && $rec['_httpCode'] >= 400) {
        return ['id'=>$raw,'title'=>'Not found','text'=>'','url'=>"#"];
      }

      $title = mcp_build_title($object, $rec);
      $url   = ($object==='contact')
               ? "{$baseUrl}/providers/salesforce/contacts/{$id}?user={$user}"
               : "https://oauth.phoneburner.biz/mcp/index.php/providers/salesforce/objects/{$object}/fields";
      $text  = json_encode($rec, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
      return ['id'=>$raw,'title'=>$title,'text'=>$text,'url'=>$url,'metadata'=>['object'=>$object]];
    }

    // Existing tools

case 'searchObjectFields': {
  $obj = $args['object'] ?? 'contact';
  $qs  = http_build_query(['user'=>$args['user'] ?? null, 'q'=>$args['q'] ?? '']);
  return http_get_json("$baseUrl/providers/salesforce/objects/$obj/fields/search?$qs", $h);
}



    case 'bootstrap': {
      $qs = http_build_query(['user'=>$args['user'] ?? null,'describe'=>$args['describe'] ?? null,'expand'=>$args['expand'] ?? null]);
      return http_get_json("$baseUrl/providers/salesforce/bootstrap?$qs", $h);
    }
    case 'listObjects': {
      $qs = http_build_query(['user'=>$args['user'] ?? null]);
      return http_get_json("$baseUrl/providers/salesforce/objects?$qs", $h);
    }
    case 'describeObjectFields': {
      $obj = $args['object'] ?? 'contact';
      $qs  = http_build_query(['user'=>$args['user'] ?? null]);
      return http_get_json("$baseUrl/providers/salesforce/objects/$obj/fields?$qs", $h);
    }
    case 'queryObjects': {
      $user = $args['user'] ?? null;
      $payload = $args; unset($payload['user']);
      return http_post_json("$baseUrl/providers/salesforce/query?" . http_build_query(['user'=>$user]), $payload, $h);
    }
    case 'getContactById': {
      $id = $args['id'] ?? '';
      $qs = http_build_query(['user'=>$args['user'] ?? null]);
      return http_get_json("$baseUrl/providers/salesforce/contacts/$id?$qs", $h);
    }
    case 'createActivity': {
      $user = $args['user'] ?? null;
      $payload = $args; unset($payload['user']);
      return http_post_json("$baseUrl/providers/salesforce/activities?" . http_build_query(['user'=>$user]), $payload, $h);
    }
  }
  return ['_error' => 'Unknown tool'];
}

// -------------------- Request handling --------------------
$sessionId = bin2hex(random_bytes(16));

if ($method === 'POST') {
  $raw = file_get_contents('php://input');
  $decoded = json_decode($raw, true);
  if ($decoded === null) {
    sse_headers($sessionId);
    sse_send(['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32700,'message'=>'Parse error']], 1);
    exit;
  }
  $batch = (isset($decoded['jsonrpc']) ? [$decoded] : $decoded);

  sse_headers($sessionId);
  $eid = 1;

  foreach ($batch as $msg) {
    $id = $msg['id'] ?? null;
    $methodName = $msg['method'] ?? '';

    if ($methodName === 'initialize') {
      $result = [
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
          'protocolVersion' => '2025-03-26',
          'capabilities' => [
            'logging' => new stdClass(),
            'tools'   => ['listChanged' => true]
          ],
          'serverInfo' => ['name'=>'MarcusMCP','version'=>'1.0.0']
        ]
      ];
      sse_send($result, $eid++);
      continue;
    }

    if ($methodName === 'tools/list') {
      $result = ['jsonrpc'=>'2.0','id'=>$id,'result'=>[ 'tools' => tool_catalog(), 'nextCursor' => null ]];
      sse_send($result, $eid++);
      continue;
    }

    if ($methodName === 'tools/call') {
      $name = $msg['params']['name'] ?? '';
      $args = $msg['params']['arguments'] ?? [];
      $toolOut = call_tool($name, $args, $BASE_URL, $token);

      $payload = [
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
          'content' => [[
            'type' => 'text',
            'text' => json_encode($toolOut, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)
          ]],
          'isError' => isset($toolOut['_error'])
        ]
      ];
      sse_send($payload, $eid++);
      continue;
    }

    sse_send(['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32601,'message'=>'Method not found']], $eid++);
  }
  exit;
}

if ($method === 'GET') {
  sse_headers($sessionId);
  sse_send(['jsonrpc'=>'2.0','method'=>'notifications/log','params'=>['level'=>'info','message'=>'MCP stream open']]);
  $i = 0;
  while (true) {
    echo ": keepalive {$i}\n\n";
    @ob_flush(); @flush();
    $i++; sleep(15);
  }
}

http_response_code(405);
json_ok(['error' => 'Method Not Allowed'], 405);
