<?php
require __DIR__ . '/includes/bootstrap.php';
header('Content-Type: text/plain');
$cfg = App::config()['database'];
try {
    $pdo = Database::connect($cfg);
    $pdo->query('SELECT 1');
    echo "connect OK\n";
} catch (Throwable $e) {
    echo 'ERR: ', get_class($e), ': ', $e->getMessage(), "\n";
    echo $e->getFile(), ':', $e->getLine(), "\n";
}
