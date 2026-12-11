<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$path = getenv('AT_ORDER_STATUS_FIXTURE') ?: '/tmp/at-order-status-fixtures.json';
if (!is_readable($path)) {
    echo "No fixture file at {$path}\n";
    exit(0);
}
$data = json_decode((string) file_get_contents($path), true);
if (!is_array($data)) {
    exit(0);
}
$tag = (string) ($data['tag'] ?? '');
$mobile = (string) ($data['mobile'] ?? '');
$jar = (string) ($data['cookieJar'] ?? '');
if (Install::isSchemaReady() && $tag !== '') {
    $pdo = Database::pdo();
    $pdo->prepare('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE order_number LIKE ?)')->execute([$tag . '%']);
    $pdo->prepare('DELETE FROM orders WHERE order_number LIKE ?')->execute([$tag . '%']);
}
if ($mobile !== '') {
    Database::pdo()->prepare('DELETE FROM customers WHERE mobile = ?')->execute([$mobile]);
}
if ($jar !== '' && is_file($jar)) {
    unlink($jar);
}
if (is_file($path)) {
    unlink($path);
}
echo "Cleaned order status fixtures (tag={$tag})\n";