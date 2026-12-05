<?php

declare(strict_types=1);

/**
 * HTTP acceptance: plan editor schedule preview AJAX (single source SubscriptionScheduleGenerator).
 *
 * php8.3 scripts/verify-subscription-plan-schedule-preview-http.php
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$fail = 0;
$ok = static function (bool $c, string $l) use (&$fail): void {
    echo ($c ? 'OK  ' : 'FAIL') . ' ' . $l . PHP_EOL;
    if (!$c) {
        ++$fail;
    }
};

if (!function_exists('curl_init')) {
    fwrite(STDERR, "curl required\n");
    exit(2);
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://localhost/veggie_tokri'), '/');
$email = trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: 'admin@apnitokri.local'));
$pass = (string) (getenv('APNI_TOKRI_VERIFY_ADMIN_PASS') ?: 'Admin12345');
$csrfField = Csrf::fieldName();

/** @return array{code: int, body: string} */
$atCurl = static function (string $cookie, string $url, array $opts = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
    ] + $opts);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return ['code' => $code, 'body' => $body];
};

$cookie = tempnam(sys_get_temp_dir(), 'atschedpv');
$loginGet = $atCurl($cookie, $base . '/admin/login');
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $loginGet['body'], $m);
$loginCsrf = $m[1] ?? '';
$ok($loginCsrf !== '', 'login form CSRF');

$loginPost = $atCurl($cookie, $base . '/admin/login', [
    CURLOPT_POST => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_POSTFIELDS => http_build_query([
        $csrfField => $loginCsrf,
        'email' => $email,
        'password' => $pass,
    ]),
]);
$ok($loginPost['code'] >= 200 && $loginPost['code'] < 400, 'admin login HTTP ok');

$planId = (int) (getenv('AT_SCHEDULE_PREVIEW_PLAN_ID') ?: 0);
if ($planId <= 0 && Install::isSchemaReady()) {
    Install::ensureConnection();
    $planId = (int) (Database::pdo()->query(
        "SELECT id FROM subscription_plans WHERE id <> 6 ORDER BY id DESC LIMIT 1"
    )->fetchColumn() ?: 0);
}
$ok($planId > 0 && $planId !== 6, 'resolve disposable plan id (not 6)');

$edit = $atCurl($cookie, $base . '/admin/subscriptions/plan-edit?id=' . $planId, [
    CURLOPT_FOLLOWLOCATION => true,
]);
preg_match('/name="' . preg_quote($csrfField, '/') . '"[^>]*value="([^"]+)"/', $edit['body'], $m2);
$formCsrf = $m2[1] ?? '';
$ok($edit['code'] === 200 && $formCsrf !== '', 'plan editor loads with CSRF');
$ok(str_contains($edit['body'], 'subscription-plan-schedule-preview.php'), 'editor embeds schedule AJAX URL');

$payload = [
    $csrfField => $formCsrf,
    'id' => (string) $planId,
    'calendar_duration_days' => '30',
    'delivery_count' => '7',
    'frequency_type' => 'custom_interval',
    'interval_days' => '3',
    'sample_start' => '2026-12-06',
    'price' => '999',
    'daily_allowance_inr' => '160',
];
$res = $atCurl($cookie, $base . '/admin/ajax/subscription-plan-schedule-preview', [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest'],
]);
$ok($res['code'] === 200, 'schedule preview AJAX 200');
$json = json_decode($res['body'], true);
$preview = is_array($json) ? ($json['data']['preview'] ?? null) : null;
$ok(is_array($preview), 'schedule preview JSON shape');
$chips = array_column((array) ($preview['dates'] ?? []), 'ymd');
$expected = [
    '2026-12-06', '2026-12-09', '2026-12-12', '2026-12-15', '2026-12-18', '2026-12-21', '2026-12-24',
];
$ok($chips === $expected, 'custom 3-day interval dates via HTTP');
$ok(($preview['frequency_label'] ?? '') === 'Every 3 days', 'frequency label Every 3 days');
$ok((int) ($preview['schedule_duration_days'] ?? 0) === 19, 'schedule duration 19 days');

$payload['calendar_duration_days'] = '7';
$conflict = $atCurl($cookie, $base . '/admin/ajax/subscription-plan-schedule-preview', [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest'],
]);
$cjson = json_decode($conflict['body'], true);
$cpv = is_array($cjson) ? ($cjson['data']['preview'] ?? []) : [];
$ok(empty($cpv['schedule_ok']), '7-day validity conflict flagged live');
$ok(is_string($cpv['warning'] ?? null) && str_contains((string) $cpv['warning'], '19'), 'conflict recommends 19-day validity');

exit($fail > 0 ? 1 : 0);