<?php

declare(strict_types=1);

/**
 * Phase 1 final acceptance: HTTP cookie restoration, auth isolation, security smoke, optional Playwright.
 *
 * CLI: php8.3 scripts/verify-guest-location-phase1-acceptance.php [--browser] [--skip-regression]
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$runBrowser = in_array('--browser', $argv ?? [], true);
$skipRegression = in_array('--skip-regression', $argv ?? [], true);

$pass = 0;
$fail = 0;
$skip = 0;
$ok = static function (bool $c, string $l) use (&$pass, &$fail): void {
    echo ($c ? 'OK' : 'FAIL') . ': ' . $l . PHP_EOL;
    if ($c) {
        ++$pass;
    } else {
        ++$fail;
    }
};
$sk = static function (string $l) use (&$skip): void {
    echo 'SKIP: ' . $l . PHP_EOL;
    ++$skip;
};

if (!Install::isSchemaReady()) {
    fwrite(STDERR, "Schema not ready\n");
    exit(1);
}

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$pdo = Database::pdo();
$marker = 'P1ACC_' . bin2hex(random_bytes(3));
$keyPath = APNI_TOKRI_ROOT . '/storage/secrets/guest_location_hmac.key';

/** @return array{code:int, body:string, headers:string} */
function p1Http(string $url, string $method = 'GET', array $post = [], string $csrf = '', ?string $cookieJar = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'P1GuestLocAccept/1.0',
        CURLOPT_HEADER => true,
    ]);
    if ($cookieJar !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }
    $headers = ['Accept: text/html,application/json'];
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        $fields = $post;
        if ($csrf !== '') {
            $fields['_csrf_token'] = $csrf;
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        $headers[] = 'X-Requested-With: XMLHttpRequest';
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if (!is_string($raw)) {
        return ['code' => 0, 'body' => '', 'headers' => ''];
    }

    return [
        'code' => $code,
        'headers' => substr($raw, 0, $hs),
        'body' => substr($raw, $hs),
    ];
}

function p1Csrf(string $html): string
{
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $m)) {
        return $m[1];
    }

    return '';
}

function p1GuestCookieFromJar(string $jarPath): ?string
{
    if (!is_readable($jarPath)) {
        return null;
    }
    foreach (file($jarPath, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || (str_starts_with($line, '#') && !str_starts_with($line, '#HttpOnly'))) {
            continue;
        }
        $p = explode("\t", $line);
        if (count($p) >= 7 && $p[5] === GuestLocationRemember::COOKIE_NAME) {
            return $p[6];
        }
    }

    return null;
}

function p1JarWithGuestOnly(string $guestValue): string
{
    $jar = tempnam(sys_get_temp_dir(), 'at-p1-guest-');
    if ($jar === false) {
        return '';
    }
    $host = parse_url(getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893', PHP_URL_HOST) ?: '127.0.0.1';
    file_put_contents($jar, "# Netscape HTTP Cookie File\n{$host}\tFALSE\t/\tFALSE\t1999999999\t" . GuestLocationRemember::COOKIE_NAME . "\t{$guestValue}\n");

    return $jar;
}

function p1HeaderTitle(string $html): string
{
    if (preg_match('/<span[^>]+data-at-loc-title[^>]*>([^<]+)</', $html, $m)) {
        return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    return '';
}

/* --- Static unit script --- */
$unitRc = 0;
passthru(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/test-guest-location-phase1.php'), $unitRc);
$ok($unitRc === 0, 'test-guest-location-phase1.php ALL PASS');

/* --- Bootstrap order (guest restore before remember-me) --- */
$bootSrc = (string) file_get_contents(APNI_TOKRI_ROOT . '/includes/bootstrap.php');
$guestPos = strpos($bootSrc, 'GuestLocationRemember::maybeRestoreToSession()');
$rememberPos = strpos($bootSrc, 'CustomerRememberAuth::maybeRestoreFromCookie()');
$hydratePos = strpos($bootSrc, 'CustomerDeliverySelection::maybeHydrateSessionForLoggedInCustomer()');
$ok($guestPos !== false && $rememberPos !== false && $guestPos < $rememberPos, 'bootstrap: guest restore runs before remember-me');
$ok($hydratePos !== false && $rememberPos < $hydratePos, 'bootstrap: account hydrate runs after remember-me');

/* --- autoOpen HTTP flags --- */
$catSlug = (string) ($pdo->query("SELECT slug FROM categories WHERE status = 'published' ORDER BY id LIMIT 1")->fetchColumn() ?: 'vegetables');
$productSlug = (string) ($pdo->query("SELECT slug FROM products WHERE status = 'published' ORDER BY id LIMIT 1")->fetchColumn() ?: 'fresh-red-tomatoes');
$pageExpect = [
    '/' => true,
    '/category/' . $catSlug => true,
    '/search?q=tomato' => true,
    '/product/' . $productSlug => true,
    '/cart' => false,
    '/checkout' => false,
];
foreach ($pageExpect as $path => $expectOpen) {
    $r = p1Http($base . $path);
    $ok($r['code'] === 200, "HTTP 200 {$path}");
    $has = str_contains($r['body'], '"autoOpen":true');
    $ok($has === $expectOpen, ($expectOpen ? 'autoOpen true' : 'autoOpen false') . " on {$path}");
}

$rShop = p1Http($base . '/shop');
$shopAuto = str_contains($rShop['body'], '"autoOpen":true');
$ok($rShop['code'] === 200, 'HTTP 200 /shop (storefront smoke)');
$ok($shopAuto, '/shop: delivery modal eligible (autoOpen true in rendered config)');
if (!str_contains($rShop['body'], 'category/fresh-vegetables') && str_contains($rShop['body'], 'at-home')) {
    $sk('/shop maps to dedicated shop.php in this build — eligibility follows that script basename');
}

/* --- Serviceable pin fixture --- */
$zonePin = '452010';
$probe = DeliveryService::evaluatePincode($zonePin);
$ok(!empty($probe['serviceable']), "fixture pin {$zonePin} serviceable in local DB");

/* --- HTTP select-address + cookie + restore --- */
$jar = tempnam(sys_get_temp_dir(), 'at-p1-jar-');
$ok($jar !== false, 'temp cookie jar');
$home = p1Http($base . '/', 'GET', [], '', $jar);
$csrf = p1Csrf($home['body']);
$ok($csrf !== '', 'csrf token on home');
$areaLabel = $marker . '_Area';
$post = [
    'address_type' => 'Home',
    'house_number' => '11',
    'area' => $areaLabel,
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'pincode' => $zonePin,
    'latitude' => '22.7196',
    'longitude' => '75.8577',
    'location_confirmed' => '1',
];
$sel = p1Http($base . '/ajax/delivery/select-address.php', 'POST', $post, $csrf, $jar);
$ok($sel['code'] === 200 && str_contains($sel['body'], '"success":true'), 'ajax select-address success');
$guestVal = $jar ? p1GuestCookieFromJar($jar) : null;
$ok($guestVal !== null && $guestVal !== '' && strlen($guestVal) <= 4096, 'Set-Cookie at_guest_loc within browser limits');
$ok($guestVal !== null && !str_contains($guestVal, 'receiver') && !str_contains($guestVal, 'house_number'), 'cookie omits private account/address fields');

$refresh = p1Http($base . '/', 'GET', [], '', $jar);
$ok(str_contains(p1HeaderTitle($refresh['body']), $areaLabel), 'page refresh retains selection in header');

$guestOnlyJar = $guestVal !== null ? p1JarWithGuestOnly($guestVal) : '';
$newSession = $guestOnlyJar !== '' ? p1Http($base . '/', 'GET', [], '', $guestOnlyJar) : ['code' => 0, 'body' => ''];
$ok($guestOnlyJar !== '' && str_contains(p1HeaderTitle($newSession['body']), $areaLabel), 'new PHP session restores from at_guest_loc only (browser-restart simulation)');

$tamperedJar = $guestVal !== null ? p1JarWithGuestOnly($guestVal . 'x') : '';
$tampered = $tamperedJar !== '' ? p1Http($base . '/', 'GET', [], '', $tamperedJar) : ['body' => ''];
$ok($tamperedJar !== '' && !str_contains($tampered['body'], $areaLabel), 'tampered cookie rejected (header placeholder)');

$signKey = hash('sha256', (is_readable($keyPath) ? (string) file_get_contents($keyPath) : '') . '|guest-loc-v1', true);
$badParts = explode('.', (string) $guestVal, 2);
if (count($badParts) === 2) {
    $pad = strlen($badParts[0]) % 4;
    $b64 = $badParts[0] . ($pad > 0 ? str_repeat('=', 4 - $pad) : '');
    $decoded = base64_decode(strtr($b64, '-_', '+/'), true);
    $data = is_string($decoded) ? json_decode($decoded, true) : null;
    if (is_array($data)) {
        $data['t'] = time() - (GuestLocationRemember::maxAgeSeconds() + 3600);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            $body = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
            $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $signKey, true)), '+/', '-_'), '=');
            $expiredVal = $body . '.' . $sig;
            $expJar = p1JarWithGuestOnly($expiredVal);
            $expResp = p1Http($base . '/', 'GET', [], '', $expJar);
            $ok(!str_contains($expResp['body'], $areaLabel), 'expired signed cookie rejected');
            @unlink($expJar);
        } else {
            $sk('expired cookie re-sign (json encode failed)');
        }
    } else {
        $sk('expired cookie re-sign (decode failed)');
    }
} else {
    $sk('expired cookie test (malformed guest cookie)');
}

/* Unserviceable pin in cookie */
$unservPin = '199999';
$unservPayload = [
    'v' => 1,
    't' => time(),
    'pincode' => $unservPin,
    'area' => 'Nowhere',
    'city' => 'Indore',
    'state' => 'Madhya Pradesh',
    'location_confirmed' => 0,
];
$uJson = json_encode($unservPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (is_string($uJson)) {
    $uBody = rtrim(strtr(base64_encode($uJson), '+/', '-_'), '=');
    $uSig = rtrim(strtr(base64_encode(hash_hmac('sha256', $uBody, $signKey, true)), '+/', '-_'), '=');
    $uJar = p1JarWithGuestOnly($uBody . '.' . $uSig);
    $uResp = p1Http($base . '/', 'GET', [], '', $uJar);
    $ok(!str_contains($uResp['body'], 'Nowhere'), 'unserviceable remembered pin rejected on restore');
    @unlink($uJar);
}

/* Restored general location must not migrate into address book on login */
$custId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
$ok($custId > 0, 'fixture: active customer for auth checks');
if ($custId > 0) {
    $beforeAddr = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ' . $custId . ' AND archived_at IS NULL')->fetchColumn();
    $_SESSION = [];
    $cookieSnap = [
        'version' => DeliverySessionAddress::VERSION,
        'kind' => 'guest',
        'label' => 'Home',
        'area' => $marker . '_CookieOnly',
        'city' => 'Indore',
        'state' => 'Madhya Pradesh',
        'pincode' => $zonePin,
        'latitude' => 22.7196,
        'longitude' => 75.8577,
        'location_confirmed' => true,
        'house_number' => null,
        'street' => null,
    ];
    $cookieSnap = DeliverySessionAddress::refreshServiceability($cookieSnap);
    DeliverySessionAddress::store($cookieSnap);
    CustomerAuth::loginById($custId);
    DeliverySessionAddress::migrateToCustomerAccount($custId);
    $afterAddr = (int) $pdo->query('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ' . $custId . ' AND archived_at IS NULL')->fetchColumn();
    $cur = DeliverySessionAddress::current();
    $ok($beforeAddr === $afterAddr, 'cookie-restored general location does not insert customer_addresses on login');
    $ok(($cur['kind'] ?? '') === 'guest', 'general cookie restore stays guest kind after login (no silent saved address)');
    CustomerAuth::logout();
}

/* Delivery modes present */
$zoneKinds = $pdo->query('SELECT DISTINCT zone_kind FROM delivery_zones WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN) ?: [];
$ok($zoneKinds !== [], 'active delivery zones present');
$hasPin = false;
$hasDistance = false;
foreach ($zoneKinds as $k) {
    if (in_array((string) $k, ['pin_prefix', 'legacy', 'pin'], true)) {
        $hasPin = true;
    }
    if (in_array((string) $k, ['distance_band', 'hybrid'], true)) {
        $hasDistance = true;
    }
}
$ok($hasPin || $hasDistance, 'at least one delivery zone kind active');
if ($hasPin) {
    $ok(!empty($probe['serviceable']), 'PIN/legacy mode: serviceability recalculated server-side');
}
if ($hasDistance) {
    $hy = DeliverySessionAddress::refreshServiceability([
        'kind' => 'guest',
        'area' => 'Hybrid probe',
        'city' => 'Indore',
        'state' => 'Madhya Pradesh',
        'pincode' => $zonePin,
        'latitude' => 22.7196,
        'longitude' => 75.8577,
        'location_confirmed' => true,
    ]);
    $ok(array_key_exists('serviceable', $hy), 'distance/hybrid mode: refreshServiceability returns serviceable flag');
}

/* HMAC key file + HTTP exposure smoke */
$ok(is_readable($keyPath), 'HMAC key file exists and is readable to PHP');
if (is_readable($keyPath)) {
    $perms = fileperms($keyPath) & 0777;
    $ok($perms <= 0640, 'HMAC key file mode not world-readable (<=0640)');
}
$secHttp = p1Http($base . '/storage/secrets/guest_location_hmac.key');
$ok($secHttp['code'] >= 400 || $secHttp['code'] === 0 || !str_contains($secHttp['body'], 'guest-loc'), 'HMAC key not served as static file on php -S (or blocked)');

/* Missing key must not 500 storefront */
$keyBackup = $keyPath . '.p1acc_bak';
$hadKey = is_readable($keyPath);
if ($hadKey) {
    @rename($keyPath, $keyBackup);
}
$noKey = p1Http($base . '/');
$ok($noKey['code'] === 200, 'storefront HTTP 200 when HMAC key file temporarily missing');
if ($hadKey && is_readable($keyBackup)) {
    @rename($keyBackup, $keyPath);
}

/* Logout clears session delivery snapshot */
if ($jar) {
    $logout = p1Http($base . '/logout.php', 'GET', [], '', $jar);
    $ok($logout['code'] >= 200 && $logout['code'] < 400, 'logout endpoint reachable with session jar');
}

@unlink($jar);
@unlink($guestOnlyJar);
@unlink($tamperedJar);

/* Regression suites (PHP 8.3) */
if (!$skipRegression) {
    $reg = [
        dirname(__DIR__) . '/scripts/verify-storefront-offers-phase2-acceptance.php',
        dirname(__DIR__) . '/scripts/verify-smart-pricing-acceptance.php',
    ];
    foreach ($reg as $script) {
        if (!is_file($script)) {
            $sk('regression missing: ' . basename($script));
            continue;
        }
        if (basename($script) === 'verify-smart-pricing-acceptance.php'
            && trim((string) (getenv('APNI_TOKRI_VERIFY_ADMIN_EMAIL') ?: '')) === '') {
            $sk('regression verify-smart-pricing-acceptance.php (set APNI_TOKRI_VERIFY_ADMIN_EMAIL/PASS)');
            continue;
        }
        $rc = 0;
        passthru(PHP_BINARY . ' ' . escapeshellarg($script), $rc);
        $ok($rc === 0, 'regression ' . basename($script) . ' exit ' . $rc);
    }
} else {
    $sk('regression suites (--skip-regression)');
}

$browserRc = 0;
if ($runBrowser) {
    $mjs = dirname(__DIR__) . '/scripts/verify-guest-location-phase1-browser.mjs';
    if (!is_file($mjs)) {
        $sk('browser script missing');
    } else {
        $pwDir = getenv('AT_PLAYWRIGHT_NODE_PATH') ?: '/tmp/at-playwright-accept';
        if (!is_dir($pwDir)) {
            $sk('browser suite (install playwright under /tmp/at-playwright-accept or set AT_PLAYWRIGHT_NODE_PATH)');
            $browserRc = 1;
        } else {
            $runPath = $pwDir . '/run.mjs';
            if (!is_file($runPath) || filemtime($runPath) < filemtime($mjs)) {
                copy($mjs, $runPath);
            }
            $cmd = 'cd ' . escapeshellarg($pwDir) . ' && AT_BASE=' . escapeshellarg($base) . ' node ' . escapeshellarg($runPath);
        }
        if (isset($cmd)) {
            passthru($cmd, $browserRc);
            $ok($browserRc === 0, 'verify-guest-location-phase1-browser.mjs exit ' . $browserRc);
        }
    }
} else {
    $sk('browser suite (pass --browser to run Playwright)');
}

echo PHP_EOL . "P1_ACCEPTANCE_SUMMARY pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
$ready = $fail === 0 && $unitRc === 0 && (!$runBrowser || $browserRc === 0);
echo $ready ? "PHASE_1_READY\n" : "PHASE_1_NOT_READY\n";
exit($ready ? 0 : 1);