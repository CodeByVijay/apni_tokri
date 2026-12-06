<?php

declare(strict_types=1);

/**
 * Shared HTTP helpers for guest-location acceptance scripts.
 */

/** @return array{code:int, body:string, headers:string} */
function glHttp(string $url, string $method = 'GET', array $post = [], string $csrf = '', ?string $cookieJar = null, bool $ajax = true): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_USERAGENT => 'GuestLocAccept/4.0',
        CURLOPT_HEADER => true,
    ]);
    if ($cookieJar !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieJar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieJar);
    }
    $headers = ['Accept: text/html,application/json,*/*'];
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        $fields = $post;
        if ($csrf !== '') {
            $fields['_csrf_token'] = $csrf;
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        if ($ajax) {
            $headers[] = 'X-Requested-With: XMLHttpRequest';
        }
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if (!is_string($raw)) {
        return ['code' => 0, 'body' => '', 'headers' => ''];
    }

    return [
        'code' => $code,
        'headers' => substr($raw, 0, $headerSize),
        'body' => substr($raw, $headerSize),
    ];
}

function glCsrf(string $html): string
{
    if (preg_match('/<meta\s+name="csrf-token"\s+content="([^"]+)"/i', $html, $m)) {
        return $m[1];
    }

    return '';
}

function glHeaderTitle(string $html): string
{
    if (preg_match('/<span[^>]+data-at-loc-title[^>]*>([^<]+)</', $html, $m)) {
        return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    return '';
}

function glAutoOpenFromHtml(string $html): ?bool
{
    if (preg_match('/id="at-dl-config"[^>]*>(\{[^<]+)/', $html, $m)) {
        $j = json_decode($m[1], true);

        return is_array($j) ? (bool) ($j['autoOpen'] ?? null) : null;
    }

    return null;
}

/** @return array<string, mixed>|null */
function glJsonBody(string $body): ?array
{
    $j = json_decode($body, true);

    return is_array($j) ? $j : null;
}

/** @return array<string, mixed>|null */
function glAjaxData(string $body): ?array
{
    $j = glJsonBody($body);
    if ($j === null || !isset($j['data']) || !is_array($j['data'])) {
        return null;
    }

    return $j['data'];
}

/** Enable local test-mode fixed OTP for HTTP auth-flow tests (does not affect production). */
function glEnsureFixedTestOtp(string $otp): void
{
    if (!preg_match('/^\d{6}$/', $otp)) {
        throw new InvalidArgumentException('fixed OTP must be 6 digits');
    }
    if (str_starts_with(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')), 'test-')) {
        require_once __DIR__ . '/restore-sms-settings.php';
    }
    AppSettings::set('sms.operation_mode', OtpSmsService::MODE_TEST);
    AppSettings::set('sms.test.fixed_otp', $otp);
    AppSettings::resetCache();
}

function glClearOtpCooldown(string $mobile): void
{
    Database::pdo()->prepare('DELETE FROM customer_otp_attempts WHERE mobile = ?')->execute([$mobile]);
}

function glHttpLogout(string $base, string $cookieJar): void
{
    $page = glHttp($base . '/my-account', 'GET', [], '', $cookieJar, false);
    $csrf = glCsrf($page['body']);
    if ($csrf === '') {
        $page = glHttp($base . '/', 'GET', [], '', $cookieJar, false);
        $csrf = glCsrf($page['body']);
    }
    if ($csrf !== '') {
        glHttp($base . '/logout', 'POST', [], $csrf, $cookieJar, false);
    }
}

/**
 * Full OTP login over HTTP (returning customer). Does not weaken rate limits — uses pre-seeded OTP row.
 *
 * @return array{ok:bool, jar:string}
 */
function glHttpOtpLoginReturning(string $base, string $mobile, string $otp, ?string $existingJar = null): array
{
    $jar = $existingJar ?? tempnam(sys_get_temp_dir(), 'at-gl-auth-');
    if ($jar === false || $jar === '') {
        return ['ok' => false, 'jar' => ''];
    }
    $ownJar = $existingJar === null;
    $loginPage = glHttp($base . '/login', 'GET', [], '', $jar, false);
  $csrf = glCsrf($loginPage['body']);
    if ($csrf === '') {
        if ($ownJar) {
            @unlink($jar);
        }

        return ['ok' => false, 'jar' => $jar];
    }
    glClearOtpCooldown($mobile);
    $loginPost = glHttp($base . '/login', 'POST', ['mobile' => $mobile], $csrf, $jar, false);
    if (!str_contains($loginPost['body'], 'Verify OTP')) {
        if ($ownJar) {
            @unlink($jar);
        }

        return ['ok' => false, 'jar' => $jar];
    }
    $csrf2 = glCsrf($loginPost['body']);
    if ($csrf2 === '') {
        $verify = glHttp($base . '/verify-otp', 'GET', [], '', $jar, false);
        $csrf2 = glCsrf($verify['body']);
    }
    if ($csrf2 === '') {
        if ($ownJar) {
            @unlink($jar);
        }

        return ['ok' => false, 'jar' => $jar];
    }
    glHttp($base . '/verify-otp', 'POST', ['otp' => $otp], $csrf2, $jar, false);
    $acct = glHttp($base . '/my-account', 'GET', [], '', $jar, false);
    $ok = $acct['code'] === 200
        && !str_contains($acct['body'], 'name="mobile"')
        && str_contains($acct['body'], 'my-account');

    return ['ok' => $ok, 'jar' => $jar];
}

function glRememberCookieFixture(PDO $pdo, int $customerId): ?string
{
    if (!CustomerRememberAuth::tablesReady()) {
        return null;
    }
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $hash = CustomerRememberAuth::hashValidator($validator);
    $pdo->prepare(
        'INSERT INTO customer_remember_tokens (customer_id, selector, token_hash, expires_at)
         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))'
    )->execute([$customerId, $selector, $hash]);

    return $selector . '.' . $validator;
}

function glJarWithRememberOnly(string $base, string $rememberValue): string
{
    $jar = tempnam(sys_get_temp_dir(), 'at-gl-rem-');
    if ($jar === false) {
        return '';
    }
    $host = parse_url($base, PHP_URL_HOST) ?: '127.0.0.1';
    file_put_contents(
        $jar,
        "# Netscape HTTP Cookie File\n{$host}\tFALSE\t/\tFALSE\t1999999999\t" . CustomerRememberAuth::COOKIE_NAME . "\t{$rememberValue}\n"
    );

    return $jar;
}