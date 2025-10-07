#!/usr/bin/env php
<?php declare(strict_types=1);

/** Put compiler in library mode so it won't run endpoint code when included */
if (!defined('ARKON_INTENT_COMPILE_LIB')) define('ARKON_INTENT_COMPILE_LIB', true);

/** Load deps at their IN-CONTAINER paths */
require_once '/app/src/mcp/provider_factory_read.php'; // ProviderFactoryRead lives here
require_once '/app/src/intent_compile.php';                // intent compiler lives here
require_once '/app/src/Services/IntentCompiler.php';
require_once '/app/src/Services/SalesforceClient.php';
require_once '/app/src/Services/DescribeService.php';
require_once '/app/src/Services/SearchService.php';

use App\Services\{IntentCompiler, SalesforceClient, DescribeService, SearchService};


/* ---------- Tiny JSON-RPC helpers ---------- */
function jr_ok($id,$result){ echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'result'=>$result], JSON_UNESCAPED_SLASHES)."\n"; }
function jr_err($id,$code,$message,$data=null){ $e=['code'=>$code,'message'=>$message]; if($data!==null)$e['data']=$data; echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'error'=>$e], JSON_UNESCAPED_SLASHES)."\n"; }
function read_line(): ?array { $l=fgets(STDIN); if($l===false) return null; $l=trim($l); if($l==='') return null; $j=json_decode($l,true); return is_array($j)?$j:null; }

/* ---------- Tools registry ---------- */
$TOOLS = [
  [
    'name'=>'crm.describe','description'=>'Describe fields for a provider object',
    'input_schema'=>['type'=>'object','properties'=>[
      'provider'=>['type'=>'string'],'user'=>['type'=>'string'],'object'=>['type'=>'string'],'apiVersion'=>['type'=>['string','null']]
    ],'required'=>['provider','user','object'],'additionalProperties'=>false],
    'output_schema'=>['type'=>'object']
  ],
  [
    'name'=>'crm.query','description'=>'Run a provider-aware query',
    'input_schema'=>['type'=>'object','properties'=>[
      'provider'=>['type'=>'string'],'user'=>['type'=>'string'],'object'=>['type'=>'string'],
      'select'=>['type'=>'array','items'=>['type'=>'string']],
      'filters'=>['type'=>['array','null']],'orderBy'=>['type'=>['array','null']],
      'limit'=>['type'=>['integer','null']],'offset'=>['type'=>['integer','null']],
      'apiVersion'=>['type'=>['string','null']]
    ],'required'=>['provider','user','object','select'],'additionalProperties'=>false],
    'output_schema'=>['type'=>'object']
  ],
  [
    'name'=>'crm.search','description'=>'Intent-based search (intent -> provider query -> results)',
    'input_schema'=>['type'=>'object','properties'=>[
      'provider'=>['type'=>'string'],'user'=>['type'=>'string'],'intent'=>['type'=>'object'],'apiVersion'=>['type'=>['string','null']]
    ],'required'=>['provider','user','intent'],'additionalProperties'=>false],
    'output_schema'=>['type'=>'object']
  ],
];

/* ---------- Provider resolver ---------- */
function get_read_provider(string $provider,string $user,?string $apiVersion) {
  if ($provider !== 'salesforce') throw new InvalidArgumentException("Unsupported provider: $provider");
  if (!class_exists('ProviderFactoryRead')) throw new RuntimeException('ProviderFactoryRead not found');
  $ver = $apiVersion ?? 'v61.0';
  return ProviderFactoryRead::forSalesforce(userRef:$user, apiVersion:$ver);
}

/* ---------- Dispatcher ---------- */
function handle_call(string $tool, array $params) {
  $provider = $params['provider'] ?? '';
  $user     = $params['user'] ?? '';
  $api      = $params['apiVersion'] ?? null;

  switch ($tool) {
    case 'crm.describe': {
  $provider = $params['provider'] ?? '';
  $user     = $params['user']     ?? '';
  $api      = $params['apiVersion'] ?? null;
  $object   = $params['object']   ?? '';

  if ($provider !== 'salesforce') {
    throw new InvalidArgumentException("Unsupported provider: $provider");
  }

  $svc = new DescribeService(new SalesforceClient($user, $api));
  return $svc->handle($object);
}
    case 'crm.query': {
  $provider = $params['provider'] ?? '';
  $user     = $params['user']     ?? '';
  $api      = $params['apiVersion'] ?? null;

  if ($provider !== 'salesforce') {
    throw new InvalidArgumentException("Unsupported provider: $provider");
  }

  $object  = $params['object'];
  $select  = $params['select'];
  $filters = $params['filters']  ?? null;
  $orderBy = $params['orderBy']  ?? null;
  $limit   = $params['limit']    ?? 50;
  $offset  = $params['offset']   ?? 0;

  $sf = new SalesforceClient($user, $api);
  return $sf->queryObjectRecords($object, $select, $filters, $orderBy, $limit, $offset);
}
    case 'crm.search': {
  $provider = $params['provider'] ?? '';
  $user     = $params['user']     ?? '';
  $api      = $params['apiVersion'] ?? null;
  $intent   = $params['intent']   ?? [];

  if ($provider !== 'salesforce') {
    throw new InvalidArgumentException("Unsupported provider: $provider");
  }

  $compiler = new IntentCompiler('salesforce');
  $sf       = new SalesforceClient($user, $api);
  $svc      = new SearchService($compiler, $sf);

  return $svc->handle($intent); // returns ['compiled'=>..., 'result'=>...]
}
    default: throw new InvalidArgumentException("Unknown tool: $tool");
  }
}

/* ---------- Main loop ---------- */
while (($req = read_line()) !== null) {
  $id = $req['id'] ?? null; $method = $req['method'] ?? ''; $params = $req['params'] ?? [];
  try {
    if     ($method === 'initialize') jr_ok($id, ['protocolVersion'=>'2024-11-05','serverInfo'=>['name'=>'arkon-mcp','version'=>'0.1.0-stdio'],'capabilities'=>['tools'=>['list'=>true,'call'=>true]]]);
    elseif ($method === 'tools/list') { global $TOOLS; jr_ok($id, ['tools'=>array_map(fn($t)=>['name'=>$t['name'],'description'=>$t['description'],'inputSchema'=>$t['input_schema'],'outputSchema'=>$t['output_schema']], $TOOLS)]); }
    elseif ($method === 'tools/call') { $name = $params['name'] ?? ''; $args = $params['arguments'] ?? []; $result = handle_call($name,$args); jr_ok($id, ['content'=>[['type'=>'json','data'=>$result]]]); }
    else jr_err($id, -32601, "Method not found: {$method}");
  } catch (\Throwable $e) {
    jr_err($id, -32000, $e->getMessage(), ['type'=>get_class($e)]);
  }
}
