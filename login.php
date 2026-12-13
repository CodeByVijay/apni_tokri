<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

Security::sendSecurityHeaders(Security::isHttps());

$error = '';
$otpSendWaitMessage = '';
$otpSendUntil = 0;
$postMobile = '';
$clientIp = OtpRateLimit::normalizeClientIp($_SERVER['REMOTE_ADDR'] ?? null);
$authNotice = CustomerAuth::consumeAuthNotice();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::requireValid();
    $mobile = isset($_POST['mobile']) && is_string($_POST['mobile']) ? $_POST['mobile'] : '';
    $postMobile = preg_replace('/\D+/', '', $mobile) ?? '';
    $normalized = Validation::normalizeMobileIndia($mobile);
    if ($normalized === null) {
        $error = OtpSmsService::publicErrorMessage(OtpSmsService::ERR_INVALID_MOBILE);
    } elseif (Install::isSchemaReady()) {
        try {
            $issued = CustomerAuth::issueOtp($normalized);
            $_SESSION['otp_pending_mobile'] = $issued['mobile'];
            // Cooldown recorded in issueOtp after successful send.
            header('Location: ' . url_base() . '/verify-otp', true, 302);
            exit;
        } catch (OtpRequestException $e) {
            WebsiteAnalytics::event('otp_request_failure', ['reason' => 'request_rejected'], null, true);
            if ($e->errorCode() === OtpSmsService::ERR_RESEND_COOLDOWN) {
                $state = OtpSendPolicy::restrictionState($normalized, $clientIp !== '' ? $clientIp : null);
                $otpSendWaitMessage = (string) ($state['message'] !== '' ? $state['message'] : OtpSendPolicy::WAIT_MESSAGE);
                $otpSendUntil = (int) $state['retry_at'];
            } else {
                $error = $e->getMessage();
            }
        } catch (Throwable $e) {
            WebsiteAnalytics::event('otp_request_failure', ['reason' => 'request_unavailable'], null, true);
            error_log('login OTP request failed: ' . get_class($e));
            $error = OtpSmsService::publicErrorMessage(OtpSmsService::ERR_SERVER_ERROR);
        }
    } elseif (AppEnvironment::isProduction()) {
        $error = 'Login is unavailable until the database is configured.';
    } else {
        $_SESSION['otp_pending_mobile'] = $normalized;
        $_SESSION['otp_demo_code'] = '123456';
        OtpResendCooldown::recordSuccessfulSend($normalized);
        header('Location: ' . url_base() . '/verify-otp', true, 302);
        exit;
    }
}

layout_public_start([
    'seo' => SeoMetadata::noindex('Login — Veggie Tokri'),
    'activeNav' => 'account',
    'showBottomNav' => false,
]);
?>
<div class="at-container py-10 md:py-16">
    <div class="grid md:grid-cols-2 gap-8 lg:gap-16 items-center max-w-4xl mx-auto">
        <div class="hidden md:block rounded-[var(--at-radius-lg)] overflow-hidden aspect-[4/5] relative">
            <img src="<?= Security::escape(asset_url('assets/images/demo/p-tomato-2.jpg')) ?>" alt="" class="w-full h-full object-cover">
            <div class="absolute inset-x-0 bottom-0 p-6 text-white" style="background:linear-gradient(180deg,transparent,rgba(19,52,33,.9))">
                <p class="at-display !text-white text-2xl">Freshness, Ready for Your Kitchen.</p>
                <p class="text-sm opacity-90 mt-1">Log in to track orders, manage subscriptions and reorder in a tap.</p>
            </div>
        </div>
        <div>
            <h1 class="at-h1">Welcome back</h1>
            <p class="mt-2 at-muted">Enter your mobile number — we’ll send a one-time password. No password to remember.</p>
            <?php if ($authNotice !== ''): ?>
                <div class="at-alert at-alert--info mt-4" role="status"><?= at_icon('info', 'w-5 h-5 flex-shrink-0') ?><span><?= Security::escape($authNotice) ?></span></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="at-alert at-alert--error mt-4" role="alert"><?= at_icon('info', 'w-5 h-5 flex-shrink-0') ?><span><?= Security::escape($error) ?></span></div>
            <?php endif; ?>
            <?php if ($otpSendWaitMessage !== ''): ?>
                <div class="at-alert at-alert--error mt-4" role="alert"><?= at_icon('info', 'w-5 h-5 flex-shrink-0') ?><span><?= Security::escape($otpSendWaitMessage) ?></span></div>
            <?php endif; ?>
            <form method="post" class="at-card mt-6" novalidate id="login-otp-form">
                <div
                    class="at-card__body grid gap-4"
                    id="login-otp-send-wrap"
                    data-send-until="<?= (int) $otpSendUntil ?>"
                >
                    <?= Csrf::field() ?>
                    <div>
                        <label class="at-label" for="mobile">Mobile number</label>
                        <div class="at-auth-mobile">
                            <span class="at-auth-mobile__prefix" aria-hidden="true">+91</span>
                            <input id="mobile" name="mobile" type="tel" class="at-input at-focusable flex-1 min-w-0" placeholder="98XXXXXXXX" inputmode="numeric" maxlength="10" autocomplete="tel-national" pattern="[6-9][0-9]{9}" required aria-invalid="false" aria-describedby="mobile-hint" value="<?= Security::escape($postMobile) ?>">
                        </div>
                        <p id="mobile-hint" class="at-field-error hidden" role="alert"></p>
                    </div>
                    <button type="submit" class="at-btn at-btn--primary at-btn--lg at-btn--block at-focusable" id="login-send-otp"<?= $otpSendUntil > time() ? ' disabled aria-disabled="true"' : '' ?>><?= $otpSendUntil > time()
                        ? 'Send OTP in ' . Security::escape(OtpResendCooldown::formatMmSs(max(0, $otpSendUntil - time())))
                        : 'Send OTP' ?></button>
                    <p class="text-xs at-muted flex gap-2"><?= at_icon('lock', 'w-4 h-4 flex-shrink-0') ?><?php
                        if (Install::isSchemaReady() || AppEnvironment::isProduction()) {
                            echo 'Secure login. Your mobile number stays private.';
                        } else {
                            echo 'Demo mode — use code 123456 on the next screen.';
                        }
                    ?></p>
                </div>
            </form>
        </div>
    </div>
</div>
<?php if ($otpSendUntil > time()): ?>
<script src="<?= Security::escape(asset_url('assets/js/otp-wait-timer.js')) ?>"></script>
<script <?= Security::cspNonceAttr() ?>>
document.addEventListener('DOMContentLoaded', function () {
  if (window.AtOtpWaitTimer) {
    window.AtOtpWaitTimer.init(document.getElementById('login-otp-send-wrap'), {
      button: '#login-send-otp',
      untilAttr: 'data-send-until',
      labelPrefix: 'Send OTP in ',
      readyLabel: 'Send OTP',
    });
  }
});
</script>
<?php endif; ?>
<?php layout_public_end(); ?>