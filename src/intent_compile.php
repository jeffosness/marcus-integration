<?php
// intent_compile.php — compile provider-neutral intent -> Salesforce SOQL (read/search only)

// ---------- helpers ----------
function read_json_file($path) {
  $s = @file_get_contents($path);
  if ($s === false) throw new RuntimeException("Cannot read $path");
  $j = json_decode($s, true);
  if (!is_array($j)) throw new RuntimeException("Invalid JSON in $path");
  return $j;
}
function soql_escape($v) {
  return str_replace(["\\", "'"], ["\\\\", "\\'"], (string)$v);
}
function arr_get($a, $k, $d=null){ return array_key_exists($k,$a) ? $a[$k] : $d; }

// ---------- locate spec base ----------
$baseCandidates = [
  '/app',                 // prefer mounted /app/spec
  dirname(__DIR__),       // /app (when running from /app/src)
  '/app/src',
  '/app/debug',
  '/var/www/html',
  '/var/www/html/src',
  '/var/www/html/debug',
  '/opt/marcus-integration',
  '/opt/marcus-integration/src'
];
$base = null;
foreach ($baseCandidates as $b) {
  if (is_dir($b . '/spec')) { $base = $b; break; }
}
if ($base === null) { http_response_code(500); echo "Cannot locate spec directory\n"; exit; }
$provider_pack_path = $base . "/spec/providers/salesforce.json";
try {
  $pack = read_json_file($provider_pack_path);
} catch (Throwable $e) {
  http_response_code(500);
  echo $e->getMessage() . "\n"; exit;
}

// ---------- read intent (HTTP POST JSON or CLI STDIN) ----------
$raw = null;
if (PHP_SAPI === 'cli') {
  $raw = stream_get_contents(STDIN);
} else {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo "Use POST with application/json body\n"; exit;
  }
  $raw = file_get_contents('php://input');
}
$intent = json_decode((string)$raw, true);
if (!is_array($intent)) {
  http_response_code(400); echo "Invalid JSON intent\n"; exit;
}

// ---------- basic intent validation (lightweight; schema step later) ----------
$action = $intent['action'] ?? null;
$object = $intent['object'] ?? null;
if (!$action || !$object) { http_response_code(400); echo "Missing action/object\n"; exit; }
if (!isset($pack['objects'][$object])) { http_response_code(400); echo "Unknown object '$object'\n"; exit; }
$cfg    = $pack['objects'][$object];
$search = $cfg['search'];
$select_map = $search['select_map'];
$filter_map = $search['filter_map'];
$order_by   = arr_get($search, 'order_by', 'LastModifiedDate DESC');
$max_page   = (int)arr_get($search['pagination'], 'page_size_max', 100);

// ---- describe meta (optional) ----
$meta = $intent['__meta']['fields'] ?? [];
$fieldType = [];
if (is_array($meta)) {
  foreach ($meta as $f) {
    if (isset($f['name'],$f['type'])) {
      $fieldType[$f['name']] = strtolower((string)$f['type']);
    }
  }
}
function _sf_is_numeric($t){ return in_array($t, ['int','double','currency','percent'], true); }
function _sf_is_bool($t){ return $t === 'boolean'; }
function _sf_is_dateish($t){ return in_array($t, ['date','datetime','time'], true); }
function _sf_allowed_ops($t){
  if (_sf_is_numeric($t)) return ['eq','gt','gte','lt','lte','in','between'];
  if (_sf_is_bool($t))    return ['eq'];
  if (_sf_is_dateish($t)) return ['eq','gt','gte','lt','lte','between'];
  return ['eq','contains','in']; // text-ish default
}

function _sf_norm_date($v){
  $v = (string)$v;
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v;                  // YYYY-MM-DD
  if (preg_match('/^(\d{4}-\d{2}-\d{2})[T\s]/', $v, $m)) return $m[1];     // take date part
  return null;
}
function _sf_norm_datetime($v){
  $v = (string)$v;
  if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $v)) return $v;         // full ISO Z
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v.'T00:00:00Z';               // date -> midnight Z
  if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $v)) return $v.'Z';      // assume Z
  return null;
}


// ---- optional sort override from intent ----
// intent.sort: { by: "<canonicalField>|native.<FieldName>", dir: "asc"|"desc" }
if (isset($intent['sort']) && is_array($intent['sort'])) {
  $sortBy  = $intent['sort']['by']  ?? null;
  $sortDir = strtolower($intent['sort']['dir'] ?? 'desc');
  $dir = ($sortDir === 'asc') ? 'ASC' : 'DESC';

  if ($sortBy) {
    // 1) canonical field (map via select_map)
    if (isset($select_map[$sortBy])) {
      $order_by = $select_map[$sortBy] . ' ' . $dir;

    // 2) provider-native field: native.<FieldName> (must exist in describe)
    } elseif (preg_match('/^native\.([A-Za-z0-9_.]+)$/', $sortBy, $mm)) {
      $fld = $mm[1]; // e.g., NumberOfEmployees, Parent.Name, Custom__c
      if (!empty($fieldType) && !array_key_exists($fld, $fieldType)) {
        http_response_code(400); echo "Unknown sort field '$fld'\n"; exit;
      }
      $order_by = $fld . ' ' . $dir;

    } else {
      http_response_code(400); echo "Invalid sort.by '$sortBy'\n"; exit;
    }
  }
}



// ---------- SELECT ----------
$want = (isset($intent['select']) && is_array($intent['select']) && count($intent['select']))
  ? $intent['select'] : array_keys($select_map);

$select_cols = [];
foreach ($want as $field) {
  if (isset($select_map[$field])) {
    $select_cols[] = $select_map[$field];
    continue;
  }
  // Allow dynamic provider fields via native.<FieldName>
  if (preg_match('/^native\.([A-Za-z0-9_.]+)$/', $field, $m)) {
    // Guardrail: allow A-Z, a-z, 0-9, underscore, dot (for relationships like Parent.Name)
    $select_cols[] = $m[1]; // e.g., Website or Parent.Name or Custom__c
    continue;
  }
  http_response_code(400); echo "Unknown select field '$field'\n"; exit;
}
$select_sql = implode(', ', $select_cols);

// ---------- WHERE ----------
$clauses = [];
if ($action === 'search') {
  $filters = $intent['filters'] ?? [];
  if (!is_array($filters) || count($filters) === 0) { http_response_code(400); echo "Search requires filters\n"; exit; }

  foreach ($filters as $f) {
    $field = $f['field'] ?? '';
    $op    = $f['op']    ?? '';
    $key   = $field . '.' . $op;

    // 1) If we have a canonical mapping, use it
    if (isset($filter_map[$key])) {
      $tpl = $filter_map[$key];

      if (array_key_exists('value', $f)) {
        $val = soql_escape($f['value']);
        $clauses[] = str_replace('{v}', $val, $tpl);
      } elseif (array_key_exists('values', $f)) {
        $MAX_IN_VALUES = 25;
        if (!is_array($f['values']) || count($f['values']) === 0) { http_response_code(400); echo "Filter 'values' must be a non-empty array\n"; exit; }
        if (count($f['values']) > $MAX_IN_VALUES) { http_response_code(400); echo "Too many values for 'in' (max $MAX_IN_VALUES)\n"; exit; }
        $vals = array_map('soql_escape', $f['values']);
        $list = "'" . implode("','", $vals) . "'";
        $clauses[] = str_replace('{list}', $list, $tpl);
      } else {
        http_response_code(400); echo "Filter missing value(s)\n"; exit;
      }
      continue;
    }

// 2) Dynamic provider fields via native.<FieldName>
if (preg_match('/^native\.([A-Za-z0-9_.]+)$/', $field, $m)) {
  $fld = $m[1]; // e.g., Industry, Website, Custom__c, Parent.Name
  $t = $fieldType[$fld] ?? null;
  $allowed = _sf_allowed_ops($t);
  if (!in_array($op, $allowed, true)) {
    http_response_code(400); echo "Unsupported op '$op' for native field '$fld' (type=".($t??'unknown').")\n"; exit;
  }

  // contains (text-like only)
  if ($op === 'contains') {
    if (!array_key_exists('value', $f)) { http_response_code(400); echo "contains requires 'value'\n"; exit; }
    $val = soql_escape($f['value']);
    $clauses[] = "$fld LIKE '%$val%'";
    continue;
  }

  // IN (...)
  if ($op === 'in') {
    if (!array_key_exists('values', $f)) { http_response_code(400); echo "in requires 'values' array\n"; exit; }
    $MAX_IN_VALUES = 25;
    if (!is_array($f['values']) || count($f['values'])===0) { http_response_code(400); echo "Filter 'values' must be a non-empty array\n"; exit; }
    if (count($f['values']) > $MAX_IN_VALUES) { http_response_code(400); echo "Too many values for 'in' (max $MAX_IN_VALUES)\n"; exit; }
    if (_sf_is_numeric($t)) {
      foreach ($f['values'] as $vv) { if (!is_numeric($vv)) { http_response_code(400); echo "Non-numeric in list for '$fld'\n"; exit; } }
      $list = implode(',', array_map(fn($n)=> (string)$n, $f['values']));
    } else {
      $vals = array_map('soql_escape', $f['values']);
      $list = "'" . implode("','", $vals) . "'";
    }
    $clauses[] = "$fld IN ($list)";
    continue;
  }

  // between (numeric/date/datetime only)
  if ($op === 'between') {
    if (!array_key_exists('values', $f) || !is_array($f['values']) || count($f['values']) !== 2) {
      http_response_code(400); echo "between requires 'values' array of length 2\n"; exit;
    }
    list($a,$b) = $f['values'];

    if (_sf_is_numeric($t)) {
      if (!is_numeric($a) || !is_numeric($b)) { http_response_code(400); echo "between on '$fld' requires numeric bounds\n"; exit; }
      $lo = (float)min($a,$b);
      $hi = (float)max($a,$b);
      $clauses[] = "($fld >= $lo AND $fld <= $hi)";
      continue;
    }

    if ($t === 'date') {
      $da = _sf_norm_date($a); $db = _sf_norm_date($b);
      if (!$da || !$db) { http_response_code(400); echo "between on '$fld' requires YYYY-MM-DD bounds\n"; exit; }
      // SOQL date/datetime literals are unquoted
      $lo = ($da <= $db) ? $da : $db;
      $hi = ($da <= $db) ? $db : $da;
      $clauses[] = "($fld >= {$lo} AND $fld <= {$hi})";
      continue;
    }

    if ($t === 'datetime') {
      $ta = _sf_norm_datetime($a); $tb = _sf_norm_datetime($b);
      if (!$ta || !$tb) { http_response_code(400); echo "between on '$fld' requires YYYY-MM-DD[THH:MM:SS[Z]] bounds\n"; exit; }
      $lo = ($ta <= $tb) ? $ta : $tb;
      $hi = ($ta <= $tb) ? $tb : $ta;
      $clauses[] = "($fld >= {$lo} AND $fld <= {$hi})";
      continue;
    }

    http_response_code(400); echo "between not supported for type ".($t??'unknown')." on '$fld'\n"; exit;
  }

  // eq / gt / gte / lt / lte
  if (in_array($op, ['eq','gt','gte','lt','lte'], true)) {
    if (!array_key_exists('value', $f)) { http_response_code(400); echo "$op requires 'value'\n"; exit; }
    $sqlOp = ['eq'=>'=','gt'=>'>','gte'=>'>=','lt'=>'<','lte'=>'<='][$op];

    if (_sf_is_bool($t)) {
      $vv = $f['value'];
      $bool = null;
      if ($vv===true || $vv==='true' || $vv==='1' || $vv===1)  $bool = 'true';
      if ($vv===false|| $vv==='false'|| $vv==='0' || $vv===0)  $bool = 'false';
      if ($bool===null) { http_response_code(400); echo "Boolean '$fld' expects true/false\n"; exit; }
      $clauses[] = "$fld $sqlOp $bool";

    } elseif (_sf_is_numeric($t)) {
      if (!is_numeric($f['value'])) { http_response_code(400); echo "Numeric compare on '$fld' requires number\n"; exit; }
      $clauses[] = "$fld $sqlOp ".$f['value'];

    } elseif ($t === 'date') {
      $lit = _sf_norm_date($f['value']);
      if (!$lit) { http_response_code(400); echo "Invalid date literal for '$fld' (use YYYY-MM-DD)\n"; exit; }
      $clauses[] = "$fld $sqlOp $lit"; // unquoted

    } elseif ($t === 'datetime') {
      $lit = _sf_norm_datetime($f['value']);
      if (!$lit) { http_response_code(400); echo "Invalid datetime for '$fld' (use YYYY-MM-DD[THH:MM:SS[Z]])\n"; exit; }
      $clauses[] = "$fld $sqlOp $lit"; // unquoted

    } else {
      $val = soql_escape($f['value']);
      $clauses[] = "$fld $sqlOp '$val'";
    }
    continue;
  }

  http_response_code(400); echo "Unsupported op '$op'\n"; exit;
}

    // 3) Unknown field/op
    http_response_code(400); echo "No filter mapping for '$key'\n"; exit;
  }
}
$where_sql = count($clauses) ? ' WHERE ' . implode(' AND ', $clauses) : '';

// ---------- LIMIT ----------
$limit = isset($intent['limit']) ? (int)$intent['limit'] : 50;
if ($limit < 1) $limit = 1;
if ($limit > $max_page) $limit = $max_page;

// ---------- FROM / final SOQL ----------
$table = ucfirst($object); // Contact, Lead, Account
if ($action === 'read') {
  $id = $intent['id'] ?? '';
  if ($id === '') { http_response_code(400); echo "READ requires 'id'\n"; exit; }
  $id = soql_escape($id);
  $soql = "SELECT $select_sql FROM $table WHERE Id = '$id' LIMIT 1";
} else { // search
  $soql = "SELECT $select_sql FROM $table$where_sql ORDER BY $order_by LIMIT $limit";
}

// ---------- respond ----------
if (PHP_SAPI === 'cli') {
  echo "SOQL:\n$soql\n";
} else {
  header('Content-Type: application/json');
  echo json_encode([
    'provider' => 'salesforce',
    'action'   => $action,
    'object'   => $object,
    'soql'     => $soql,
    'limit'    => $limit
  ], JSON_UNESCAPED_SLASHES);
}
