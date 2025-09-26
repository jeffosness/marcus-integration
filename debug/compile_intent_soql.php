<?php
// Minimal "compiler" to turn a provider-neutral intent into a Salesforce SOQL string.
// Scope: action=search, object=contact. No network calls.

// ---- helpers ----
function read_json($path) {
  $s = @file_get_contents($path);
  if ($s === false) { fwrite(STDERR, "Cannot read $path\n"); exit(1); }
  $j = json_decode($s, true);
  if (!is_array($j)) { fwrite(STDERR, "Invalid JSON in $path\n"); exit(1); }
  return $j;
}
function soql_escape($v) {
  // Escape backslash and single quote for SOQL string literals.
  return str_replace(["\\", "'"], ["\\\\", "\\'"], (string)$v);
}
function arr_get($a, $k, $d=null){ return array_key_exists($k,$a) ? $a[$k] : $d; }

// ---- load specs ----
// Try common mount points, prefer the dedicated /app/spec mount
$baseCandidates = [
  '/app',                 // <- prefer mounted /app/spec
  dirname(__DIR__),       // /app (when running from /app/debug)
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
if ($base === null) { fwrite(STDERR, "Cannot locate spec directory\n"); exit(1); }

$provider_pack = $base . "/spec/providers/salesforce.json";
$pack = read_json($provider_pack);

// ---- load intent: read JSON from STDIN if provided, else use a default demo ----
// Non-blocking read so the script doesn't hang when no stdin is provided.
$stdin = '';
if (defined('STDIN')) {
  stream_set_blocking(STDIN, false);
  $stdin = stream_get_contents(STDIN);
}
if (is_string($stdin) && trim($stdin) !== '') {
  $intent = json_decode($stdin, true);
  if (!is_array($intent)) { fwrite(STDERR, "Invalid JSON intent on STDIN\n"); exit(1); }
} else {
  $intent = [
    "version" => "1.0",
    "action"  => "search",
    "object"  => "contact",
    "select"  => ["id","firstName","lastName","email","phone","accountName"],
    "filters" => [
      ["field"=>"name","op"=>"contains","value"=>"Acme"],
      ["field"=>"email","op"=>"eq","value"=>"sales@acme.com"]
    ],
    "limit"   => 25
  ];
}


// ---- compile: only contact/search for now ----
$obj = $intent["object"];
if (!isset($pack["objects"][$obj])) { fwrite(STDERR, "Provider pack missing object '$obj'\n"); exit(1); }
$cfg = $pack["objects"][$obj];
$search = $cfg["search"];

$select_map = $search["select_map"];
$filter_map = $search["filter_map"];
$order_by   = arr_get($search, "order_by", "LastModifiedDate DESC");
$max_page   = (int)arr_get($search["pagination"], "page_size_max", 100);

// --- SELECT ---
$want = (isset($intent["select"]) && is_array($intent["select"]) && count($intent["select"])) ? $intent["select"] : array_keys($select_map);
$select_cols = [];
foreach ($want as $field) {
  if (!isset($select_map[$field])) { fwrite(STDERR, "Unknown select field '$field'\n"); exit(1); }
  $select_cols[] = $select_map[$field];
}
$select_sql = implode(", ", $select_cols);

// --- WHERE ---
$clauses = [];
foreach ($intent["filters"] as $f) {
  $key = $f["field"] . "." . $f["op"];
  if (!isset($filter_map[$key])) { fwrite(STDERR, "No filter mapping for '$key'\n"); exit(1); }
  $tpl = $filter_map[$key];

  if (isset($f["value"])) {
    $val = soql_escape($f["value"]);
    $clauses[] = str_replace("{v}", $val, $tpl);
} elseif (isset($f["values"])) {
  // Guardrail: cap list length for IN (...)
  $MAX_IN_VALUES = 25; // tweak later if needed
  if (!is_array($f["values"]) || count($f["values"]) === 0) {
    fwrite(STDERR, "Filter 'values' must be a non-empty array\n"); exit(1);
  }
  if (count($f["values"]) > $MAX_IN_VALUES) {
    fwrite(STDERR, "Too many values for 'in' (max $MAX_IN_VALUES)\n"); exit(1);
  }
  $vals = array_map('soql_escape', $f["values"]);
  $list = "'" . implode("','", $vals) . "'";
  $clause = str_replace("{list}", $list, $tpl);
  $clauses[] = $clause;
} else {
    fwrite(STDERR, "Filter missing value(s)\n"); exit(1);
  }
}
$where_sql = count($clauses) ? " WHERE " . implode(" AND ", $clauses) : "";

// --- LIMIT ---
$limit = isset($intent["limit"]) ? (int)$intent["limit"] : 50;
if ($limit < 1) $limit = 1;
if ($limit > $max_page) $limit = $max_page;

// --- FROM / final SOQL ---
$table = ucfirst($obj); // Contact, Lead, Account

if (isset($intent['action']) && $intent['action'] === 'read') {
  // READ: require id, no ORDER BY, LIMIT 1
  if (empty($intent['id'])) { fwrite(STDERR, "READ requires 'id'\n"); exit(1); }
  $id = soql_escape($intent['id']);
  $soql = "SELECT $select_sql FROM $table WHERE Id = '$id' LIMIT 1";
} else {
  // SEARCH (default): optional WHERE + ORDER BY + LIMIT
  $soql = "SELECT $select_sql FROM $table$where_sql ORDER BY $order_by LIMIT $limit";
}

// --- output ---
echo "INTENT:\n" . json_encode($intent, JSON_PRETTY_PRINT) . "\n\n";
echo "SOQL:\n$soql\n";
