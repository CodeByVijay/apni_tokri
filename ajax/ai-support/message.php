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
    Ajax::error('The message is too long.', 413);
}
Csrf::requireValid();
if (!AiSupportSettings::available('floating') && !AiSupportSettings::available('contact')) {
    Ajax::error('The assistant is unavailable.', 503);
}

$settings = AiSupportSettings::get();
$retention = (int) $settings['retention'];
$history = (int) $settings['history'];
$action = AiSupportSettings::text($_POST, 'action');
if (!in_array($action, ['', 'resume', 'new', 'clear'], true)) {
    Ajax::error('Unknown conversation action.');
}
$scope = AiSupportSettings::text($_POST, 'scope');
if ($scope !== '' && !hash_equals(AiSupportMemory::browserScope(), $scope)) {
    Ajax::error('The chat session changed. Reload to continue.', 409, 'chat_scope');
}
if ($action === 'resume' && $scope !== '' && ($_POST['scope_only'] ?? '') === '1') {
    Ajax::success();
}
if ($action !== '') {
    try {
        if (!AiSupportStore::takeRateLimit('memory', $settings)) {
            Ajax::error('Please wait before changing your conversation again.', 429);
        }
        $owner = AiSupportMemory::owner($action !== 'resume' || $retention > 0);
        if ($action === 'resume') {
            $state = $owner !== null && $retention !== 0 ? AiSupportMemory::load($owner, $retention) : null;
            Ajax::success(['turns' => $state ? AiSupportMemory::visible($owner, $state, $settings) : []]);
        }
        AiSupportMemory::reset($owner, $action === 'clear');
        Ajax::success(['turns' => []]);
    } catch (Throwable $e) {
        Ajax::error('The conversation could not be loaded or reset.', 503);
    }
}

$message = AiSupportSettings::text($_POST, 'message');
$limit = min(AiSupportSettings::MAX_MESSAGE, max(1, (int) $settings['message_length']));
if ($message === '' || !mb_check_encoding($message, 'UTF-8') || mb_strlen($message) > $limit) {
    Ajax::error('Enter a message of 1 to ' . $limit . ' characters.');
}

$start = hrtime(true);
$nonce = AiSupportSettings::text($_POST, 'nonce');
$retryOf = AiSupportSettings::text($_POST, 'retry_of');
if (($nonce !== '' && !preg_match('/^[a-f0-9]{32}$/D', $nonce))
    || ($retryOf !== '' && !preg_match('/^[a-f0-9]{32}$/D', $retryOf))) {
    Ajax::error('Invalid message identifier.');
}

try {
    $owner = AiSupportMemory::owner(true);
    if (($last = $_SESSION['ai_support_last_message'] ?? null) && $last['owner'] === $owner && $nonce !== '' && $last['nonce'] === $nonce) {
        $lastPause = (int) ($last['retry_until'] ?? 0);
        if ($lastPause > time()) {
            header('Retry-After: ' . ($lastPause - time()));
            Ajax::success($last['response'], '', 429);
        }
        if ($lastPause === 0) {
            Ajax::success($last['response']);
        }
    }
    if (($_SESSION['ai_support_busy'][$owner]['until'] ?? 0) > time()) {
        Ajax::error('Please wait for the current reply.', 409);
    }
    if (!AiSupportStore::takeRateLimit('chat', $settings)) {
        header('Retry-After: ' . (60 - time() % 60));
        Ajax::error('Too many messages. Please wait a minute or contact support.', 429, 'chat_rate');
    }
    $language = AiSupportService::language($message);
    $customer = [
        'id' => $nonce !== '' ? $nonce : bin2hex(random_bytes(16)),
        'question' => AiSupportKitchen::safety($message, $language) === null ? AiSupportStore::transcriptText($message) : '[Redacted]',
        'asked_at' => time(),
        'retry_of' => $retryOf,
    ];
    $remaining = AiSupportModeration::remaining($owner);
    if ($remaining > 0) {
        header('Retry-After: ' . $remaining);
        Ajax::success(AiSupportModeration::reply(null, 'cooldown', $remaining, $language)
            + array_intersect_key($customer, array_flip(['question', 'asked_at'])), '', 429);
    }
    if ($settings['moderation'] === '1' && !AiSupportService::denied($message) && !AiSupportService::unauthorizedShopping($message)) {
        $category = AiSupportModeration::classify($message);
        if ($category === 'complaint') {
            // Log the category, then let the privacy gate and assistant handle the conversation.
            AiSupportModeration::incident($owner, $category, (int) $settings['abuse_threshold'], (int) $settings['cooldown_minutes']);
            $category = null;
        }
        if ($category !== null) {
            $incident = AiSupportModeration::incident($owner, $category, (int) $settings['abuse_threshold'], (int) $settings['cooldown_minutes']);
            $response = AiSupportModeration::reply($category, $incident['outcome'], $incident['seconds'], $language);
            $customer['at'] = time();
            if ($category === 'unrelated' && $incident['seconds'] === 0) {
                try {
                    $state = AiSupportMemory::begin($owner, $retention);
                    AiSupportMemory::save($owner, $state, $retention, $history, $language, $response, $customer);
                } catch (Throwable $e) {
                    error_log('AI support: could not save support conversation state.');
                }
            }
            $response += array_intersect_key($customer, array_flip(['question', 'asked_at', 'at']));
            if ($nonce !== '') {
                $_SESSION['ai_support_last_message'] = [
                    'owner' => $owner, 'nonce' => $nonce, 'response' => $retention > 0 ? $response : array_diff_key($response, ['question' => true]),
                    'retry_until' => $incident['seconds'] > 0 ? time() + $incident['seconds'] : 0,
                ];
            }
            if ($incident['seconds'] > 0) {
                header('Retry-After: ' . $incident['seconds']);
            }
            Ajax::success($response, '', $incident['seconds'] > 0 ? 429 : 200);
        }
    }
    $state = AiSupportMemory::begin($owner, $retention);
} catch (Throwable $e) {
    Ajax::error('The assistant is temporarily unavailable.', 503);
}

$context = $history > 0 ? $state['summary']['context'] : [];
$pageProduct = AiSupportSettings::text($_POST, 'product');
if ($pageProduct !== '' && preg_match('/^[a-z0-9_-]{1,180}$/iD', $pageProduct)) {
    $context['page'] = $pageProduct;
}
$language = AiSupportService::language($message, $state['summary']['language'] ?? null);
if (isset($_SESSION['ai_support_busy'][$owner])) {
    unset($_SESSION['ai_support_busy'][$owner]);
}
$_SESSION['ai_support_busy'][$owner] = ['ticket' => $state['revision'], 'until' => time() + 70];
$_SESSION['ai_support_busy'] = array_slice($_SESSION['ai_support_busy'], -6, null, true);
session_write_close();

$date = DeliveryConfig::now()->format('Y-m-d');
try {
    $result = AiSupportService::answer($message, $settings, $context, $language, $date);
    $language = $result['language'] ?? $language;
} catch (Throwable $e) {
    $result = AiSupportService::fallback($settings, $language, true) + ['retry' => true];
}

session_start();
$current = AiSupportMemory::owner(false) === $owner
    && ($_SESSION['ai_support_busy'][$owner]['ticket'] ?? '') === $state['revision'];
if ($current) {
    unset($_SESSION['ai_support_busy'][$owner]);
    if (isset($result['cart_proposal'])) {
        try {
            $result['confirmation'] = AiSupportShopping::stageProposal($owner, $result['cart_proposal']);
        } catch (Throwable $e) {
            $result['error'] = true;
        }
    } elseif (in_array($result['action'] ?? '', ['add', 'remove', 'update', 'double'], true)) {
        try {
            if ($result['action'] === 'add') {
                $details = AiSupportKitchen::understand($message, []);
                $details['terms'] = array_values(array_diff($details['terms'], ['add', 'cart', 'basket', 'tokri', 'onto',
                    'dono', 'item', 'items', 'products', 'daal', 'kar', 'both', 'pack', 'packs', 'डालें', 'कार्ट', 'दोनों']));
                if ($details['terms'] !== []) {
                    $terms = AiSupportKitchen::focusedTerms($details['terms']);
                    $selected = AiSupportKitchen::rank(AiSupportPublicData::products($terms, false, null), $details, true);
                    $context['slugs'] = array_keys($selected);
                }
            }
            $result['confirmation'] = AiSupportShopping::stage($owner, $result['action'], $context, $message);
            if ($result['confirmation'] === null) {
                $result['answer'] .= "\n" . ['Choose the exact product or quantity in the cart below.',
                    'नीचे कार्ट में सही उत्पाद या मात्रा चुनें।', 'Neeche cart mein exact product ya quantity chunein.'][$language];
            }
        } catch (Throwable $e) {
            $result['error'] = true;
        }
    }
    $customer['at'] = time();
    try {
        $current = AiSupportMemory::save($owner, $state, $retention, $history, empty($result['sensitive']) ? $language : null, $result, $customer);
    } catch (Throwable $e) {
        error_log('AI support: could not save conversation state.');
        $current = false;
    }
}
$public = array_intersect_key($result, array_flip(['answer', 'products', 'links', 'error', 'retry', 'panel', 'confirmation', 'suggestions', 'bundle', 'notice', 'intent']))
    + array_intersect_key($customer, array_flip(['question', 'asked_at', 'at']));
if ($current && $nonce !== '') {
    $_SESSION['ai_support_last_message'] = [
        'owner' => $owner, 'nonce' => $nonce, 'response' => $retention > 0 ? $public : array_diff_key($public, ['question' => true]),
    ];
}
session_write_close();

try {
    AiSupportStore::record($state['conversation'], $date, $result['question'], $result, (int) ((hrtime(true) - $start) / 1000000), $current);
    if (random_int(1, 30) === 1) {
        AiSupportStore::purge(true);
    }
} catch (Throwable $e) {
    error_log('AI support: could not save or expire usage.');
}
if (!$current && !$result['error']) {
    // This browser switched to a different conversation while the provider was answering.
    Ajax::error('The conversation changed. Send your message again.', 409);
}

Ajax::success($public);
