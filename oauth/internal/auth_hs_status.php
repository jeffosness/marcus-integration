<?php
declare(strict_types=1);
header('Content-Type: application/json');

$hdr = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? '';
if($hdr !== getenv('TOKEN_SERVICE_SHARED_SECRET')){ http_response_code(401); echo json_encode(['error'=>'unauthorized']); exit; }

$userId = $_GET['userId'] ?? '';
if($userId===''){ echo json_encode(['error'=>'bad_request','detail'=>'missing userId']); exit; }

try{
  $pdo=new PDO("mysql:host=".getenv('DB_HOST').";dbname=".getenv('DB_NAME').";charset=utf8mb4", getenv('DB_USER'), getenv('DB_PASS'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $s=$pdo->prepare("SELECT tenant_id, subject_user_id FROM auth_user_links WHERE provider='hubspot' AND user_slug=? LIMIT 1");
  $s->execute([$userId]); $link=$s->fetch(PDO::FETCH_ASSOC);
  if(!$link){ echo json_encode(['error'=>'unknown_user']); exit; }

  $t=$pdo->prepare("SELECT updated_at FROM oauth_tokens WHERE provider='hubspot' AND tenant_id=? AND subject_user_id=? LIMIT 1");
  $t->execute([$link['tenant_id'],$link['subject_user_id']]); $tok=$t->fetch(PDO::FETCH_ASSOC);

  $resp=['provider'=>'hubspot','userId'=>$userId,'tenantId'=>$link['tenant_id'],'subject'=>$link['subject_user_id']];
  $resp += $tok ? ['connected'=>true,'status'=>'active'] : ['connected'=>false,'status'=>'reauthorize_required'];
  echo json_encode($resp);
}catch(Throwable $e){ http_response_code(500); echo json_encode(['error'=>'server_error']); }
