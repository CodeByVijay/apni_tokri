<?php

declare(strict_types=1);

define('APNI_TOKRI_CACHE_SCHEMA_READINESS', true);
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once APNI_TOKRI_ROOT . '/includes/catalogue/helpers.php';
require_once APNI_TOKRI_ROOT . '/includes/ai_support/moderation.php';

Security::sendSecurityHeaders(Security::isHttps(), true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Ajax::error('Method not allowed.', 405);
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) {
    Ajax::error('The shopping request is too large.', 413);
}
Csrf::requireValid();
if (!AiSupportSettings::available('floating') && !AiSupportSettings::available('contact')) {
    Ajax::error('The assistant is unavailable.', 503);
}

$settings = AiSupportSettings::get();
$action = AiSupportSettings::text($_POST, 'action');
if (!in_array($action, ['cart', 'delivery', 'offers', 'add', 'change', 'confirm', 'cancel'], true)) {
    Ajax::error('Choose a valid shopping action.');
}
$scope = AiSupportSettings::text($_POST, 'scope');
if ($scope !== '' && !hash_equals(AiSupportMemory::browserScope(), $scope)) {
    Ajax::error('The chat session changed. Reload to continue.', 409, 'chat_scope');
}
if ($action !== 'delivery' && $settings['cart_actions'] !== '1') {
    Ajax::error('Chat shopping actions are disabled.', 403);
}
try {
    if (!AiSupportStore::takeRateLimit($action === 'delivery' ? 'coverage' : 'shop', $settings)) {
        Ajax::error('Please wait before trying another shopping action.', 429);
    }
    if ($action === 'cancel') {
        $token = AiSupportSettings::text($_POST, 'token');
        if (!preg_match('/^[a-f0-9]{32}$/D', $token)) {
            Ajax::error('Invalid confirmation.');
        }
        $owner = AiSupportMemory::owner(false);
        if ($owner !== null) {
            AiSupportShopping::cancel($owner, $token);
        }
        Ajax::success();
    }
    if (in_array($action, ['cart', 'delivery', 'offers'], true)) {
        $pin = AiSupportSettings::text($_POST, 'pincode');
        if ($pin !== '' && !preg_match('/^[1-9][0-9]{5}$/D', $pin)) {
            Ajax::error('Enter a valid six-digit pincode.');
        }
        Ajax::success(match ($action) {
            'delivery' => AiSupportShopping::delivery($pin),
            'offers' => ['offers' => AiSupportShopping::offers()],
            'cart' => AiSupportShopping::cart(),
        });
    }

    $allowed = match ($action) {
        'add' => ['items'],
        'change' => ['line', 'qty', 'before'],
        'confirm' => ['token'],
    };
    if (array_diff(array_keys($_POST), ['_csrf_token', 'action', 'nonce', 'scope', ...$allowed]) !== []) {
        Ajax::error('Choose a valid shopping action.');
    }
    $nonce = AiSupportSettings::text($_POST, 'nonce');
    if (!preg_match('/^[a-f0-9]{32}$/D', $nonce)) {
        Ajax::error('Invalid confirmation.');
    }
    $owner = AiSupportMemory::owner(true);
    $remaining = AiSupportModeration::remaining($owner);
    if ($remaining > 0) {
        header('Retry-After: ' . $remaining);
        Ajax::error('Chat is temporarily paused. You can still shop on the site or contact support.', 429, 'chat_cooldown');
    }

    $subject = CustomerAuth::id() === null
        ? hash('sha256', 'ai-cart-guest:' . session_id()) : AiSupportModeration::subject($owner);
    $fields = [
        'items' => AiSupportSettings::text($_POST, 'items'),
        'line' => AiSupportSettings::text($_POST, 'line'),
        'qty' => AiSupportSettings::text($_POST, 'qty'),
        'before' => AiSupportSettings::text($_POST, 'before'),
        'token' => AiSupportSettings::text($_POST, 'token'),
    ];
    $result = AiSupportShopping::serializeCart($subject, static function () use ($owner, $subject, $nonce, $action, $fields): array {
        if (!AiSupportStore::claimCartRequest($subject, $nonce)) {
            throw new InvalidArgumentException('This shopping action was already submitted.');
        }
        if ($action === 'add') {
            $rows = json_decode($fields['items'], true, 4);
            if (!is_array($rows)) {
                throw new InvalidArgumentException('Choose valid products.');
            }
            $effect = hash('sha256', serialize([$subject, $rows]));
            if (($_SESSION['ai_support_last_add'][$effect] ?? 0) > microtime(true) - 1.2) {
                throw new InvalidArgumentException('These items were just submitted. Check your cart.');
            }
            $_SESSION['ai_support_last_add'] = [$effect => microtime(true)];

            return AiSupportShopping::direct($rows);
        }
        if ($action === 'confirm') {
            return AiSupportShopping::confirm($owner, $fields['token']);
        }
        if (!preg_match('/^\d{1,2}$/D', $fields['qty']) || !preg_match('/^\d{1,2}$/D', $fields['before'])) {
            throw new InvalidArgumentException('Enter a valid cart quantity.');
        }

        return AiSupportShopping::change($fields['line'], (int) $fields['qty'], (int) $fields['before']);
    });
    Ajax::success($result);
} catch (InvalidArgumentException $e) {
    Ajax::error($e->getMessage(), 409);
} catch (Throwable $e) {
    Ajax::error('The shopping action could not be completed. Check your cart before trying again.', 503);
}
