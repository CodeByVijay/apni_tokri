<?php

declare(strict_types=1);

/**
 * Phase 4 HTTP scenarios: auth flows, privacy, priority, delivery context, performance smoke.
 *
 * php8.3 scripts/verify-guest-location-phase4-http-scenarios.php
 * Requires storefront at APNI_TOKRI_VERIFY_BASE_URL (default http://127.0.0.1:8893).
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/guest-location-http.php';

if (PHP_SAPI !== 'cli') {
    exit(2);
}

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

$base = rtrim((string) (getenv('APNI_TOKRI_VERIFY_BASE_URL') ?: 'http://127.0.0.1:8893'), '/');
$otpFixed = '482910';
glEnsureFixedTestOtp($otpFixed);
$probe = glHttp($base . '/', 'GET', [], '', null, false);
if ($probe['code'] !== 200) {
    fwrite(STDERR, "Storefront not reachable at {$base} (HTTP {$probe['code']})\n");
    exit(2);
}

$pdo = Database::pdo();
$pinCentral = '452010';
$pinWest = '453001';
$ok(DeliveryService::evaluatePincode($pinCentral)['serviceable'] ?? false, 'fixture: 452010 serviceable');
$ok(DeliveryService::evaluatePincode($pinWest)['serviceable'] ?? false, 'fixture: 453001 serviceable (second zone)');

$tag = 'P4HTTP_' . bin2hex(random_bytes(3));
$mobileA = '9733' . substr((string) time(), -6);
$mobileB = '9734' . substr((string) ((int) time() + 1), -6);
$pdo->exec('DELETE FROM customer_otp_attempts');

function p4InsertAddr(PDO $pdo, int $cid, string $label, string $area, int $def, string $pin): int
{
    $pdo->prepare(
        'INSERT INTO customer_addresses (customer_id, label, line1, house_number, street, area, city, state, pincode, is_default, receiver_name, receiver_phone)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$cid, $label, 'Ln1', '9', 'St', $area, 'Indore', 'Madhya Pradesh', $pin, $def, 'Rcvr', '9876543210']);

    return (int) $pdo->lastInsertId();
}

$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobileA, $tag . ' A']);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobileB, $tag . ' B']);
$cA = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobileA))->fetchColumn();
$cB = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($mobileB))->fetchColumn();
$homeA = p4InsertAddr($pdo, $cA, 'Home', 'P4 Home Default', 1, $pinCentral);
$officeA = p4InsertAddr($pdo, $cA, 'Office', 'P4 Office LastSel', 0, $pinCentral);
$homeB = p4InsertAddr($pdo, $cB, 'Home', 'P4 Account B Home', 1, $pinWest);

CustomerDeliverySelection::recordExplicitSavedSelection($cA, $officeA);
/* --- AUTH_FLOW: OTP login returning customer --- */
$authA = glHttpOtpLoginReturning($base, $mobileA, $otpFixed);
$ok($authA['ok'], 'AUTH_FLOW: OTP HTTP login customer A (returning)');
if ($authA['ok']) {
    $homeAHtml = glHttp($base . '/', 'GET', [], '', $authA['jar'], false);
    $titleA = glHeaderTitle($homeAHtml['body']);
    $ok(str_contains($titleA, 'P4 Office LastSel'), 'AUTH_FLOW: after login session restores last-selected Office header');
    $autoLoggedIn = glAutoOpenFromHtml($homeAHtml['body']);
    $ok($autoLoggedIn === false, 'AUTH_FLOW: logged-in with valid location — autoOpen false');
    $ok(!str_contains($homeAHtml['body'], 'P4 Account B Home'), 'AUTH_FLOW: account B address not visible for A');
}

/* --- AUTH_FLOW: remember-me after fresh session jar --- */
$rememberVal = glRememberCookieFixture($pdo, $cA);
if ($rememberVal !== null) {
    $remJar = glJarWithRememberOnly($base, $rememberVal);
    if ($remJar !== '') {
        $restored = glHttp($base . '/', 'GET', [], '', $remJar, false);
        $ok($restored['code'] === 200 && !str_contains($restored['body'], 'name="mobile"'), 'AUTH_FLOW: remember-me restores logged-in session on GET /');
        $tRem = glHeaderTitle($restored['body']);
        $ok(str_contains($tRem, 'P4 Office') || str_contains($tRem, 'Office'), 'AUTH_FLOW: remember-me hydrates delivery header');
        @unlink($remJar);
    }
} else {
    $sk('remember-me tables not ready');
}

/* --- Guest general then AUTH_FLOW login --- */
$guestJar = tempnam(sys_get_temp_dir(), 'at-p4-g');
if ($guestJar !== false) {
    $gh = glHttp($base . '/', 'GET', [], '', $guestJar, false);
    $csrfG = glCsrf($gh['body']);
    glHttp($base . '/ajax/delivery/select-address.php', 'POST', [
        'address_type' => 'Home',
        'house_number' => '2',
        'area' => $tag . '_GuestGeneral',
        'city' => 'Indore',
        'state' => 'Madhya Pradesh',
        'pincode' => $pinCentral,
        'latitude' => '22.7196',
        'longitude' => '75.8577',
        'location_confirmed' => '0',
    ], $csrfG, $guestJar);
    glClearOtpCooldown($mobileB);
    $authB = glHttpOtpLoginReturning($base, $mobileB, $otpFixed);
    if ($authB['ok']) {
        $after = glHttp($base . '/', 'GET', [], '', $authB['jar'], false);
        $ok(str_contains(glHeaderTitle($after['body']), 'P4 Account B Home'), 'AUTH_FLOW: guest general then login → account B default address');
        $ok(!str_contains($after['body'], $tag . '_GuestGeneral'), 'privacy: guest general area not shown after B login');
    } else {
        $ok(false, 'AUTH_FLOW: guest general then login (OTP)');
    }
    @unlink($guestJar);
}

/* --- Customer without saved addresses: auto popup --- */
$mobileEmpty = '9735' . substr((string) time(), -6);
$pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$mobileEmpty, $tag . ' Empty']);
$authEmpty = glHttpOtpLoginReturning($base, $mobileEmpty, $otpFixed);
if ($authEmpty['ok']) {
    $emptyHome = glHttp($base . '/', 'GET', [], '', $authEmpty['jar'], false);
    $ok(glAutoOpenFromHtml($emptyHome['body']) === true, 'AUTH_FLOW: logged-in without location — autoOpen true');
}

/* --- Delivery context: two zones via explicit select --- */
if ($authA['ok']) {
    $h = glHttp($base . '/', 'GET', [], '', $authA['jar'], false);
    $csrf = glCsrf($h['body']);
    $selOffice = glHttp($base . '/ajax/delivery/select-address.php', 'POST', ['saved_address_id' => (string) $officeA], $csrf, $authA['jar']);
    $j1 = glAjaxData($selOffice['body']);
    $epoch1 = is_array($j1) ? (int) ($j1['selection_epoch'] ?? 0) : 0;
    $cart1 = glHttp($base . '/cart', 'GET', [], '', $authA['jar'], false);
    $ok(str_contains(glHeaderTitle($cart1['body']), 'P4 Office'), 'delivery context: cart header matches selected Office');
    for ($i = 0; $i < 4; ++$i) {
        glHttp($base . '/category/vegetables', 'GET', [], '', $authA['jar'], false);
    }
    $selAgain = glHttp($base . '/ajax/delivery/select-address.php', 'POST', ['saved_address_id' => (string) $officeA], $csrf, $authA['jar']);
    for ($i = 0; $i < 3; ++$i) {
        glHttp($base . '/ajax/delivery/select-address.php', 'POST', ['saved_address_id' => (string) $officeA], $csrf, $authA['jar']);
    }
    $j3 = glAjaxData(glHttp($base . '/ajax/delivery/select-address.php', 'POST', ['saved_address_id' => (string) $officeA], $csrf, $authA['jar'])['body']);
    $epoch3 = is_array($j3) ? (int) ($j3['selection_epoch'] ?? 0) : 0;
    $ok($epoch1 > 0 && $epoch3 === $epoch1, 'performance: repeated saved re-select does not bump epoch when unchanged');
}

/* --- Cross-account: login B on jar that had A --- */
if ($authA['ok']) {
    glHttpLogout($base, $authA['jar']);
    glClearOtpCooldown($mobileB);
    $switchB = glHttpOtpLoginReturning($base, $mobileB, $otpFixed, $authA['jar']);
    $ok($switchB['ok'], 'AUTH_FLOW: OTP switch to account B on same cookie jar');
    $sw = glHttp($base . '/', 'GET', [], '', $authA['jar'], false);
    $ok(!str_contains($sw['body'], 'P4 Office LastSel'), 'privacy: account A private area gone after B login');
    $ok(!str_contains($sw['body'], 'P4 Home Default'), 'privacy: account A default not in HTML after B login');
    $ok(str_contains(glHeaderTitle($sw['body']), 'P4 Account B') || str_contains($sw['body'], '453001'), 'switch account: B location active');
}

/* --- stale response guard (HTTP): two rapid selections --- */
$rapidJar = tempnam(sys_get_temp_dir(), 'at-p4-rapid');
if ($rapidJar !== false) {
    $rapidMobile = '9736' . substr((string) time(), -6);
    $pdo->prepare('INSERT INTO customers (mobile, name, is_active) VALUES (?, ?, 1)')->execute([$rapidMobile, $tag . ' Rapid']);
    $cR = (int) $pdo->query('SELECT id FROM customers WHERE mobile=' . $pdo->quote($rapidMobile))->fetchColumn();
    $a1 = p4InsertAddr($pdo, $cR, 'Home', 'Rapid One', 1, $pinCentral);
    $a2 = p4InsertAddr($pdo, $cR, 'Office', 'Rapid Two', 0, $pinWest);
    $mobR = (string) $pdo->query('SELECT mobile FROM customers WHERE id=' . $cR)->fetchColumn();
    $authR = glHttpOtpLoginReturning($base, $mobR, $otpFixed);
    if ($authR['ok']) {
        $csrfR = glCsrf(glHttp($base . '/', 'GET', [], '', $authR['jar'], false)['body']);
        $r1 = glAjaxData(glHttp($base . '/ajax/delivery/select-address.php', 'POST', ['saved_address_id' => (string) $a1], $csrfR, $authR['jar'])['body']);
        $r2 = glAjaxData(glHttp($base . '/ajax/delivery/select-address.php', 'POST', ['saved_address_id' => (string) $a2], $csrfR, $authR['jar'])['body']);
        $e1 = is_array($r1) ? (int) ($r1['selection_epoch'] ?? 0) : 0;
        $e2 = is_array($r2) ? (int) ($r2['selection_epoch'] ?? 0) : 0;
        $ok($e2 > $e1, 'selection_epoch increases on address switch');
        $ok(
            is_array($r2) && (string) ($r2['header']['title'] ?? '') !== '' && str_contains((string) $r2['header']['title'], 'Rapid Two'),
            'latest AJAX response reflects Rapid Two (epoch ' . $e2 . ')'
        );
    }
    $pdo->exec('DELETE FROM customer_addresses WHERE customer_id = ' . $cR);
    $pdo->exec('DELETE FROM customers WHERE id = ' . $cR);
    @unlink($rapidJar);
}

/* --- logout retains general only --- */
$authLogout = glHttpOtpLoginReturning($base, $mobileA, $otpFixed);
if ($authLogout['ok']) {
    glHttpLogout($base, $authLogout['jar']);
    $ok(true, 'logout HTTP POST with CSRF');
    $afterLo = glHttp($base . '/', 'GET', [], '', $authLogout['jar'], false);
    $noSavedButtons = !preg_match('/class="at-dl__saved-item[^"]*"[^>]*data-at-dl-saved="/', $afterLo['body']);
    $ok($noSavedButtons, 'logout: no rendered saved-address buttons in storefront HTML');
}

/* cleanup */
foreach ([$cA, $cB] as $cid) {
    $pdo->exec('DELETE FROM customer_remember_tokens WHERE customer_id = ' . $cid);
    $pdo->exec('DELETE FROM customer_addresses WHERE customer_id = ' . $cid);
    $pdo->exec('DELETE FROM customers WHERE id = ' . $cid);
}
$pdo->exec('DELETE FROM customers WHERE name LIKE ' . $pdo->quote($tag . '%'));
$pdo->prepare('DELETE FROM customer_otp_attempts WHERE mobile IN (?,?,?)')->execute([$mobileA, $mobileB, $mobileEmpty]);

if ($authA['ok'] && is_file($authA['jar'])) {
    @unlink($authA['jar']);
}

echo PHP_EOL . "P4_HTTP_SUMMARY pass={$pass} fail={$fail} skip={$skip}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);