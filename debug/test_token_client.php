<?php
require __DIR__ . '/../src/lib/token_client.php';
try {
    $t = get_fresh_token('00Dfn000006B849');
    echo "OK\n";
    echo json_encode($t, JSON_PRETTY_PRINT) . "\n";
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
