<?php
// Library/endpoint mode guard
if (!defined("ARKON_INTENT_COMPILE_LIB")) { define("ARKON_INTENT_COMPILE_LIB", false); }
// intent_compile.php — compile provider-neutral intent -> Salesforce SOQL (read/search only)

// ---------- helpers ----------


// --- ARKON: text normalization & LIKE escaping helpers ---------------------

/**
 * Strip problematic characters from user text before compiling into SOQL:
 * - Remove Unicode replacement char U+FFFD ( )
 * - Remove all control characters
 * - Trim whitespace
 */
function arkon_normalize_text(string $s): string {
  // remove U+FFFD
  $s = preg_replace('/\x{FFFD}/u', '', $s);
  // remove other control chars
  $s = preg_replace('/[\p{C}]/u', '', $s);
  return trim($s);
}

/**
 * Escape SOQL LIKE meta-characters:
 * - First escape backslash itself
 * - Then escape % and _
 * Use with "ESCAPE '\'"
 */
function arkon_soql_like_escape(string $s): string {
  $s = str_replace('\\', '\\\\', $s); // backslash ? escaped backslash
  $s = str_replace('%',  '\\%',  $s); // literal percent
  $s = str_replace('_',  '\\_',  $s); // literal underscore
  return $s;
}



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


/**
 * Public compiler: provider-neutral intent -> provider-specific query plan.
 * For now we only support 'salesforce'.
 *
 * @param array  $intent   The intent payload (already decoded JSON)
 * @param string $provider e.g. 'salesforce'
 * @return array {
 *   provider: 'salesforce',
 *   object:   (canonical) 'contact'|'lead'|'account',
 *   select:   string[]  // provider-native field list for SELECT
 *   orderBy:  string    // e.g. 'LastModifiedDate DESC'
 *   limit:    int,
 *   soql:     string    // full provider-native SOQL (fallback for providers that support raw queries)
 * }
 *
 * NOTE: This mirrors the logic the script executes when called as an HTTP/CLI endpoint,
 * but returns data instead of printing a response.
 */
function compile_intent_to_provider_query(array $intent, string $provider): array {
  if ($provider !== 'salesforce') {
    throw new InvalidArgumentException("Unsupported provider: $provider");
  }

  // ---- locate repo/spec base (mirrors the script’s logic) ----
  $candidates = [
    dirname(__DIR__),     // repo root if running from src/*
    getcwd(),             // current working dir (CLI)
    __DIR__,              // this file’s dir
  ];
  $base = null;
  foreach ($candidates as $b) {
    if (is_dir($b . '/spec')) { $base = $b; break; }
  }
  if ($base === null) {
    throw new RuntimeException("Cannot locate spec directory");
  }

  // ---- load provider pack ----
  $pack = read_json_file($base . "/spec/providers/salesforce.json");

  // ---- validate minimal intent ----
  $action = $intent['action'] ?? null;
  $object = $intent['object'] ?? null;
  if (!$action || !$object) {
    throw new InvalidArgumentException("Missing action/object");
  }
  $object = strtolower((string)$object);
  if (!in_array($object, ['contact','lead','account'], true)) {
    throw new InvalidArgumentException("Unsupported object '$object'");
  }
  if (!in_array($action, ['search','read'], true)) {
    throw new InvalidArgumentException("Unsupported action '$action'");
  }

  // ---- pull mappings from provider pack ----
  $objPack    = $pack['objects'][$object] ?? null;
  if (!$objPack) throw new RuntimeException("No provider pack for object '$object'");
  $search     = $objPack['search'] ?? null;
  if (!$search) throw new RuntimeException("No search config for '$object'");
  $select_map = $search['select_map'] ?? [];
  $filter_map = $search['filter_map'] ?? [];
  $order_by   = arr_get($search, 'order_by', 'LastModifiedDate DESC');
  $max_page   = (int)arr_get($search['pagination'] ?? [], 'page_size_max', 100);

  // ---- optional describe meta to help type-awareness (same as script) ----
  $meta = $intent['__meta']['fields'] ?? [];
  $fieldType = [];
  if (is_array($meta)) {
    foreach ($meta as $f) {
      if (isset($f['name'],$f['type'])) $fieldType[$f['name']] = strtolower((string)$f['type']);
    }
  }
  $is_numeric = fn($t) => in_array($t, ['int','double','currency','percent'], true);
  $is_bool    = fn($t) => $t === 'boolean';
  $is_dateish = fn($t) => in_array($t, ['date','datetime','time'], true);

  $allowed_ops = function($t) use($is_numeric,$is_bool,$is_dateish){
    if ($is_numeric($t)) return ['eq','gt','gte','lt','lte','in','between'];
    if ($is_bool($t))    return ['eq'];
    if ($is_dateish($t)) return ['eq','gt','gte','lt','lte','between'];
    return ['eq','contains','in']; // text-ish default
  };

  $norm_date = function($v){
    $v = (string)$v;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v;
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[T\s]/', $v, $m)) return $m[1];
    return null;
  };
  $norm_datetime = function($v){
    $v = (string)$v;
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $v)) return $v;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v.'T00:00:00Z';
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $v)) return $v.'Z';
    return null;
  };

  // ---- sort override (intent.sort) ----
  if (isset($intent['sort']) && is_array($intent['sort'])) {
    $sortBy = $intent['sort']['by'] ?? null;
    $dir    = strtolower($intent['sort']['dir'] ?? 'desc');
    if ($sortBy) {
      if (isset($select_map[$sortBy])) {
        $order_by = $select_map[$sortBy] . ' ' . ($dir === 'asc' ? 'ASC' : 'DESC');
      } elseif (str_starts_with((string)$sortBy, 'native.')) {
        $fld = substr((string)$sortBy, 7);
        if ($fld === '') throw new InvalidArgumentException("Invalid native sort field");
        $order_by = $fld . ' ' . ($dir === 'asc' ? 'ASC' : 'DESC');
      } else {
        throw new InvalidArgumentException("Invalid sort.by '$sortBy'");
      }
    }
  }

  // ---- SELECT list ----
  $want = (isset($intent['select']) && is_array($intent['select']) && count($intent['select']))
    ? $intent['select'] : array_keys($select_map);

  $select_cols = [];
  foreach ($want as $field) {
    if (isset($select_map[$field])) {
      $select_cols[] = $select_map[$field];
      continue;
    }
    // allow native.* escape hatch
    if (str_starts_with((string)$field, 'native.')) {
      $fld = substr((string)$field, 7);
      if ($fld === '') throw new InvalidArgumentException("Invalid native select field");
      $select_cols[] = $fld;
      continue;
    }
    throw new InvalidArgumentException("Unknown select field '$field'");
  }
  $select_sql = implode(', ', $select_cols);

  // ---- WHERE (only for search) ----
  $clauses = [];
  if ($action === 'search') {
    $filters = $intent['filters'] ?? [];
    if (!is_array($filters) || count($filters) === 0) {
      throw new InvalidArgumentException("Search requires filters");
    }
    foreach ($filters as $f) {
      $field = $f['field'] ?? '';
      $op    = $f['op']    ?? '';
      $key   = $field . '.' . $op;

      // 1) canonical mapped filters
      if (isset($filter_map[$key])) {
        $tpl = $filter_map[$key];
        if (array_key_exists('value', $f)) {
          $val = soql_escape($f['value']);
          $clauses[] = str_replace('{v}', $val, $tpl);
          continue;
        } elseif (array_key_exists('values', $f)) {
          $vals = $f['values'];
          if (!is_array($vals) || count($vals) === 0) {
            throw new InvalidArgumentException("Filter 'values' must be a non-empty array");
          }
          $MAX_IN_VALUES = 25;
          if (count($vals) > $MAX_IN_VALUES) {
            throw new InvalidArgumentException("Too many values for 'in' (max $MAX_IN_VALUES)");
          }
          $vals = array_map('soql_escape', $vals);
          $list = "'" . implode("','", $vals) . "'";
          $clauses[] = str_replace('{list}', $list, $tpl);
          continue;
        }
        throw new InvalidArgumentException("Filter missing value(s)");
      }

      // 2) generic fallback by type
      $fld = $select_map[$field] ?? (str_starts_with((string)$field,'native.') ? substr((string)$field,7) : null);
      if ($fld === null) throw new InvalidArgumentException("Unknown field '$field'");

      $t = $fieldType[$field] ?? null; // best effort
      $op = strtolower($op);

      if ($op === 'contains') {
        if (!array_key_exists('value', $f)) throw new InvalidArgumentException("contains requires 'value'");
        $val = arkon_normalize_text((string)$f['value']);      // strip U+FFFD, control chars, trim
        $val = arkon_soql_like_escape($val);                   // escape \ % _
        // NOTE: ESCAPE '\\' requires double escaping in PHP literal
        $clauses[] = sprintf("%s LIKE '%%%s%%' ESCAPE '\\\\'", $fld, $val);
        continue;
      }

      if ($op === 'in') {
        $vals = $f['values'] ?? null;
        if (!is_array($vals) || count($vals) === 0) {
          throw new InvalidArgumentException("Filter 'values' must be a non-empty array");
        }
        $MAX_IN_VALUES = 25;
        if (count($vals) > $MAX_IN_VALUES) {
          throw new InvalidArgumentException("Too many values for 'in' (max $MAX_IN_VALUES)");
        }
        $vals = array_map('soql_escape', $vals);
        $list = "'" . implode("','", $vals) . "'";
        $clauses[] = "$fld IN ($list)";
        continue;
      }

      if ($op === 'between') {
        $a = $f['a'] ?? null; $b = $f['b'] ?? null;
        if ($a === null || $b === null) throw new InvalidArgumentException("between requires 'a' and 'b'");
        if ($t === 'date') {
          $ta = $norm_date($a); $tb = $norm_date($b);
          if (!$ta || !$tb) throw new InvalidArgumentException("between on '$fld' requires YYYY-MM-DD bounds");
          $lo = ($ta <= $tb) ? $ta : $tb;
          $hi = ($ta <= $tb) ? $tb : $ta;
          $clauses[] = "($fld >= $lo AND $fld <= $hi)";
          continue;
        }
        if ($t === 'datetime') {
          $ta = $norm_datetime($a); $tb = $norm_datetime($b);
          if (!$ta || !$tb) throw new InvalidArgumentException("between on '$fld' requires YYYY-MM-DD[THH:MM:SS[Z]] bounds");
          $lo = ($ta <= $tb) ? $ta : $tb;
          $hi = ($ta <= $tb) ? $tb : $ta;
          $clauses[] = "($fld >= {$lo} AND $fld <= {$hi})";
          continue;
        }
        throw new InvalidArgumentException("between not supported for type ".($t??'unknown')." on '$fld'");
      }

      if (in_array($op, ['eq','gt','gte','lt','lte'], true)) {
        if (!array_key_exists('value', $f)) throw new InvalidArgumentException("$op requires 'value'");
        $sqlOp = ['eq'=>'=','gt'=>'>','gte'=>'>=','lt'=>'<','lte'=>'<='][$op];

        if ($is_bool($t)) {
          $vv = $f['value'];
          $bool = null;
          if ($vv===true || $vv==='true' || $vv==='1' || $vv===1)  $bool = 'true';
          if ($vv===false|| $vv==='false'|| $vv==='0' || $vv===0)  $bool = 'false';
          if ($bool===null) throw new InvalidArgumentException("Boolean '$fld' expects true/false");
          $clauses[] = "$fld $sqlOp $bool";

        } elseif ($is_numeric($t)) {
          if (!is_numeric($f['value'])) throw new InvalidArgumentException("Numeric compare on '$fld' requires number");
          $clauses[] = "$fld $sqlOp ".$f['value'];

        } elseif ($t === 'date') {
          $lit = $norm_date($f['value']);
          if (!$lit) throw new InvalidArgumentException("Invalid date literal for '$fld' (use YYYY-MM-DD)");
          $clauses[] = "$fld $sqlOp $lit";

        } elseif ($t === 'datetime') {
          $lit = $norm_datetime($f['value']);
          if (!$lit) throw new InvalidArgumentException("Invalid datetime for '$fld' (use YYYY-MM-DD[THH:MM:SS[Z]])");
          $clauses[] = "$fld $sqlOp $lit";

        } else {
          $raw = (string)$f['value'];
          $val = soql_escape(arkon_normalize_text($raw));
          $clauses[] = "$fld $sqlOp '$val'";
        }
        continue;
      }

      throw new InvalidArgumentException("Unsupported op '$op'");
    } // end foreach filters

    // If we get here with no clauses, it's an error in search mode
    if (count($clauses) === 0) {
      throw new InvalidArgumentException("Search requires at least one valid filter");
    }
  } // end WHERE

  $where_sql = count($clauses) ? ' WHERE ' . implode(' AND ', $clauses) : '';

  // ---- LIMIT ----
  $limit = isset($intent['limit']) ? (int)$intent['limit'] : 50;
  if ($limit < 1) $limit = 1;
  if ($limit > $max_page) $limit = $max_page;

  // ---- final SOQL ----
  $table = ucfirst($object); // Contact, Lead, Account
  if ($action === 'read') {
    $id = $intent['id'] ?? '';
    if ($id === '') throw new InvalidArgumentException("READ requires 'id'");
    $id = soql_escape($id);
    $soql = "SELECT $select_sql FROM $table WHERE Id = '$id' LIMIT 1";
  } else { // search
    $soql = "SELECT $select_sql FROM $table$where_sql ORDER BY $order_by LIMIT $limit";
  }

  return [
    'provider' => 'salesforce',
    'object'   => $object,       // canonical lower-case (contact/lead/account)
    'select'   => $select_cols,  // provider-native fields
    'orderBy'  => $order_by,
    'limit'    => $limit,
    'soql'     => $soql,
  ];
}


// ---------- locate spec base ----------
if (!ARKON_INTENT_COMPILE_LIB && (basename(__FILE__) === basename($_SERVER["SCRIPT_FILENAME"] ?? ""))) {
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
     $val = arkon_normalize_text((string)$f['value']);
     $val = arkon_soql_like_escape($val);
     $clauses[] = sprintf("%s LIKE '%%%s%%' ESCAPE '\\\\'", $fld, $val);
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
      // treat as string/text: normalize before escaping
      $raw = (string)$f['value'];
      $val = soql_escape(arkon_normalize_text($raw));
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
}
