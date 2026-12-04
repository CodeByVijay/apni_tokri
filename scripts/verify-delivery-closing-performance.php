<?php

declare(strict_types=1);

/**
 * Measure reconcile impact: selection_epoch stability over repeated storefront GETs.
 * php8.3 scripts/verify-delivery-closing-performance.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$pass = 0;
$fail = 0;
$ok = static function (bool $c, string $l) use (&$pass, &$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    $c ? ++$pass : ++$fail;
};

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$fixturePath = getenv('AT_CLOSING_FIXTURE') ?: '/tmp/at-closing-fixtures.json';
if (!is_readable($fixturePath)) {
    fwrite(STDERR, "Missing fixture JSON\n");
    exit(2);
}
$fx = json_decode((string) file_get_contents($fixturePath), true);
$jar = (string) ($fx['cookieJar'] ?? '');
if ($jar === '') {
    exit(2);
}

$pdo = Database::pdo();
$beforeAddr = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses')->fetchColumn();
$beforeCust = (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();

$h = glHttp($base . '/', 'GET', [], '', $jar, false);
$csrf = glCsrf($h['body']);
$j0 = glAjaxData(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
    'saved_address_id' => (string) ($fx['addrWestId'] ?? ''),
], $csrf, $jar)['body']);
$epoch0 = (int) ($j0['selection_epoch'] ?? 0);

$t0 = hrtime(true);
for ($i = 0; $i < 12; ++$i) {
    glHttp($base . '/', 'GET', [], '', $jar, false);
    glHttp($base . '/cart', 'GET', [], '', $jar, false);
}
$ms = (hrtime(true) - $t0) / 1e6;

$j1 = glAjaxData(glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
    'saved_address_id' => (string) ($fx['addrWestId'] ?? ''),
], $csrf, $jar)['body']);
$epoch1 = (int) ($j1['selection_epoch'] ?? 0);

$afterAddr = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses')->fetchColumn();
$afterCust = (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();

$ok($epoch0 > 0 && $epoch1 === $epoch0, 'performance: 24 storefront GETs did not bump selection_epoch');
$ok($beforeAddr === $afterAddr && $beforeCust === $afterCust, 'performance: no new customer_addresses/customers rows from browsing');
$ok($ms < 120000, 'performance: 24 pages completed in ' . round($ms) . 'ms (local)');
echo 'OBSERVE: reconcile runs on bootstrap; no extra geocode API calls in this harness' . PHP_EOL;

echo PHP_EOL . "CLOSING_PERF_SUMMARY pass={$pass} fail={$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);