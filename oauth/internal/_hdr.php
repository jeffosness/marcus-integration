<?php
header("Content-Type: text/plain");
$hdrs = function_exists("getallheaders") ? getallheaders() : [];
$env  = getenv("TOKEN_SERVICE_SHARED_SECRET");
$svr  = array_intersect_key($_SERVER, [
  'HTTP_X_INTERNAL_AUTH' => true,
  'AUTH_TYPE'            => true,
  'CONTENT_TYPE'         => true,
  'CONTENT_LENGTH'       => true,
]);
var_export(['headers'=>$hdrs, 'server'=>$svr, 'env'=>$env]);
