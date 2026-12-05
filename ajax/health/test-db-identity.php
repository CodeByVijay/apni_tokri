<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (!ApniTokriTestDbPointer::isHttpRequestAllowed()) {
    http_response_code(404);
    echo json_encode(['ok' => false], JSON_THROW_ON_ERROR);
    exit;
}

try {
    Install::ensureConnection();
    $name = (string) Database::pdo()->query('SELECT DATABASE()')->fetchColumn();
    echo json_encode(['ok' => true, 'database' => $name], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'reason' => 'db_error', 'message' => $e->getMessage()], JSON_THROW_ON_ERROR);
}