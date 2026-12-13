<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/kpi/reports.php';
require_once APNI_TOKRI_ROOT . '/includes/meta/finance/evidence.php';

try {
    $file = $argv[1] ?? '';
    $apply = ($argv[2] ?? null) === '--apply';
    if ($argc > 3 || ($argc === 3 && !$apply) || !is_file($file) || !is_readable($file) || filesize($file) > 262144) {
        throw new InvalidArgumentException('Use: php scripts/import-marketing-expense-evidence.php /private/file.json [--apply]');
    }
    $records = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($records)) {
        throw new InvalidArgumentException('The input must be a JSON list.');
    }
    echo json_encode(MarketingExpenseEvidence::import($records, $apply), JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (InvalidArgumentException | DomainException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, "The expense evidence could not be imported. Check the file format and schema.\n");
    exit(1);
}
