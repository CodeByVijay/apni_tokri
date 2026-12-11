<?php

declare(strict_types=1);

// php8.3 scripts/run-in-disposable-db.php scripts/test-admin-notification-channels.php
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once __DIR__ . '/includes/subscription_test_fulfilment_fixture.php';

TestScriptSafety::assertDisposableDatabaseOrAbort();
$pdo = Database::pdo();
$passed = 0;
$failed = 0;

function checkNotification(bool $ok, string $label): void
{
    global $passed, $failed;
    $ok ? ++$passed : ++$failed;
    fwrite($ok ? STDOUT : STDERR, ($ok ? 'OK   ' : 'FAIL ') . $label . PHP_EOL);
}

function adminChannelJobs(string $event, ?string $reference = null): array
{
    $query = Database::pdo()->prepare('SELECT * FROM notification_queue WHERE event_type = ? ORDER BY id');
    $query->execute([$event]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);

    return $reference === null ? $rows : array_values(array_filter($rows, static function (array $row) use ($reference): bool {
        $payload = json_decode((string) $row['payload_json'], true);
        return ($payload['reference'] ?? $payload['vars']['order_number'] ?? '') === $reference;
    }));
}

function processAdminChannelJob(array $job): array
{
    return NotificationQueueService::claimAndProcessByIdempotencyKey($job['channel'], $job['idempotency_key']);
}

function runNotificationCronsTogether(string $file): void
{
    $children = [];
    for ($i = 0; $i < 2; ++$i) {
        $process = proc_open([PHP_BINARY, APNI_TOKRI_ROOT . '/cron/' . $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start cron process.');
        }
        $children[] = [$process, $pipes];
    }
    foreach ($children as [$process, $pipes]) {
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        checkNotification(proc_close($process) === 0, $file . ' exits successfully ' . trim($output));
    }
}

function processWithSmtpPeer(array $job, string $dialog): array
{
    $serverCode = <<<'SERVER'
require $argv[1];
$listener = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($listener, false), PHP_EOL;
$client = stream_socket_accept($listener, 8);
if ($client !== false) {
    $argv[2]($client, false, '', '');
}
SERVER;
    $process = proc_open([PHP_BINARY, '-r', $serverCode, __DIR__ . '/includes/smtp_test_peer.php', $dialog], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start mock SMTP server.');
    }
    try {
        $address = trim((string) fgets($pipes[1]));
        SmtpMailer::setStreamConnector(static fn () => stream_socket_client('tcp://' . $address, $errno, $error, 3));
        return processAdminChannelJob($job);
    } finally {
        SmtpMailer::setStreamConnector(null);
        fclose($pipes[1]);
        proc_close($process);
    }
}

$events = array_fill_keys(array_diff(PushAdminSettings::KNOWN_EVENTS, ['admin.test']), 1);
$telegram = ['enabled' => '1', 'bot_token' => '12345678:' . str_repeat('A', 34), 'chat_id' => '-1001234567890', 'events' => $events];
$email = ['enabled' => '1', 'recipients' => "ops@example.test\nfinance@example.test", 'events' => $events];
$confirmed = PushAdminNotificationService::EVENT_ORDER_CONFIRMED;
checkNotification(Install::installedSchemaVersion() === Install::SCHEMA_VERSION, 'Fresh installer schema version matches');
checkNotification(!AdminNotificationChannels::enabled('telegram') && !AdminNotificationChannels::enabled('email'), 'Both new channels default to disabled');
checkNotification((int) $pdo->query("SELECT COUNT(*) FROM notification_templates WHERE event_type LIKE 'admin.%' AND channel='email'")->fetchColumn() === 8, 'Eight editable admin email templates are seeded');
checkNotification(AdminNotificationChannels::save('telegram', $telegram) === null, 'Telegram settings save');
$secret = $pdo->query("SELECT setting_value, is_encrypted FROM settings WHERE setting_key='notifications.admin.telegram.bot_token'")->fetch();
checkNotification((int) $secret['is_encrypted'] === 1 && $secret['setting_value'] !== $telegram['bot_token'], 'Bot Token is encrypted at rest');
checkNotification(AdminNotificationChannels::save('telegram', array_replace($telegram, ['bot_token' => ''])) === null
    && AdminNotificationChannels::hasBotToken(), 'Blank token preserves existing secret');
checkNotification(AdminNotificationChannels::save('telegram', array_replace($telegram, ['chat_id' => 'bad'])) !== null, 'Invalid Chat ID rejected');
checkNotification(AdminNotificationChannels::save('email', array_replace($email, ['recipients' => 'Ops@example.test,ops@example.test'])) !== null, 'Case-insensitive duplicate address rejected');

$customer = (int) $pdo->query('SELECT MIN(id) FROM customers')->fetchColumn();
$address = (int) $pdo->query('SELECT MIN(id) FROM customer_addresses')->fetchColumn();
$variant = (int) $pdo->query('SELECT MIN(id) FROM product_variants')->fetchColumn();
$makeOrder = static function (
    string $number, string $status, string $gateway, string $paymentStatus = 'pending', bool $createAttempt = true
) use ($pdo, $customer, $address, $variant): int {
    $pdo->prepare('INSERT INTO orders (order_number, customer_id, customer_address_id, status, subtotal, grand_total, payment_status, placed_at)
        VALUES (?, ?, ?, ?, 100, 100, ?, NOW())')->execute([$number, $customer, $address, $status, $paymentStatus]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO order_items (order_id, variant_id, product_name, variant_name, quantity, unit_price, line_total)
        VALUES (?, ?, 'Tomato', '500 g', 1, 100, 100)")->execute([$id, $variant]);
    if ($createAttempt) {
        $pdo->prepare("INSERT INTO payments (order_id, gateway, amount, status, idempotency_key) VALUES (?, ?, 100, 'created', ?)")
            ->execute([$id, $gateway, 'pay_' . $number]);
    }
    return $id;
};

$cod = $makeOrder('AT-QA-COD', 'confirmed', 'cod');
NotificationDispatcher::orderPlacedPendingPayment($cod);
NotificationDispatcher::orderConfirmed($cod);
$jobs = adminChannelJobs($confirmed, 'AT-QA-COD');
checkNotification(array_column($jobs, 'channel') === ['telegram_admin'], 'Confirmed COD without capture queues Telegram only and deduplicates repeated triggers');
checkNotification(str_contains($jobs[0]['payload_json'] ?? '', 'Cash on delivery (Pending)'), 'COD message identifies payment mode and status');

$telegramCalls = 0;
PaymentHttp::$testHandler = static function () use (&$telegramCalls): array {
    ++$telegramCalls;
    return ['ok' => false, 'status' => 429, 'json' => ['error_code' => 429, 'parameters' => ['retry_after' => 240]]];
};
processAdminChannelJob($jobs[0]);
$waiting = NotificationQueueService::adminRow((int) $jobs[0]['id']);
$retryAt = (int) $pdo->query('SELECT TIMESTAMPDIFF(SECOND, NOW(), next_retry_at) FROM notification_queue WHERE id=' . (int) $jobs[0]['id'])->fetchColumn();
checkNotification($waiting['status'] === 'pending' && $waiting['error_code'] === 'telegram_rate_limited' && $retryAt >= 235, 'Telegram 429 uses retry_after');
$pdo->exec('UPDATE notification_queue SET scheduled_at=NOW(), next_retry_at=NOW() WHERE id=' . (int) $jobs[0]['id']);
PaymentHttp::$testHandler = static function () use (&$telegramCalls): array {
    ++$telegramCalls;
    return ['ok' => true, 'status' => 200, 'json' => ['ok' => true, 'result' => ['message_id' => 1]]];
};
processAdminChannelJob($jobs[0]);
processAdminChannelJob($jobs[0]);
checkNotification($telegramCalls === 2 && NotificationQueueService::adminRow((int) $jobs[0]['id'])['status'] === 'sent', 'Successful Telegram row is not sent again');

$invalid = $makeOrder('AT-QA-UNAUTHORIZED', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($invalid);
$invalidJob = adminChannelJobs($confirmed, 'AT-QA-UNAUTHORIZED')[0];
PaymentHttp::$testHandler = static fn () => ['ok' => false, 'status' => 401, 'json' => ['error_code' => 401]];
processAdminChannelJob($invalidJob);
$failedJob = NotificationQueueService::adminRow((int) $invalidJob['id']);
checkNotification($failedJob['status'] === 'failed' && $failedJob['error_code'] === 'telegram_credentials', 'Invalid Telegram credentials fail permanently');

AppSettings::set('payment.test_mode', '1');
AppSettings::set(SmtpSettingsService::KEY_ENABLED, '0');
$pdo->prepare("UPDATE customers SET email='customer@example.test' WHERE id=?")->execute([$customer]);
SubscriptionTestFulfilmentFixture::ensureServiceableAddress($pdo, $customer);
$online = $makeOrder('AT-QA-ONLINE', 'pending_payment', 'simulate');
NotificationDispatcher::orderPlacedPendingPayment($online);
checkNotification(adminChannelJobs($confirmed, 'AT-QA-ONLINE') === [], 'An unpaid online order does not trigger confirmation');
$capture = PaymentService::completePayment('AT-QA-ONLINE', 'simulate', 'pay_qa_online', 'order_qa_online', 100, 'INR', 'pay_AT-QA-ONLINE');
$replay = PaymentService::completePayment('AT-QA-ONLINE', 'simulate', 'pay_qa_online', 'order_qa_online', 100, 'INR', 'pay_AT-QA-ONLINE');
checkNotification(!empty($capture['ok']) && !empty($replay['idempotent'])
    && count(adminChannelJobs($confirmed, 'AT-QA-ONLINE')) === 1, 'Online capture confirms once through the real payment completion path');
checkNotification((int) $pdo->query("SELECT COUNT(*) FROM notification_queue WHERE event_type='payment.success' AND recipient='customer@example.test'")->fetchColumn() === 1,
    'Customer payment email still uses its own event and recipient');

$pendingTelegram = $makeOrder('AT-QA-CHAT-CHANGE', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($pendingTelegram);
$oldJob = adminChannelJobs($confirmed, 'AT-QA-CHAT-CHANGE')[0];
AdminNotificationChannels::save('telegram', array_replace($telegram, ['chat_id' => '-1001234567891', 'bot_token' => '']));
processAdminChannelJob($oldJob);
checkNotification(NotificationQueueService::adminRow((int) $oldJob['id'])['status'] === 'cancelled', 'A chat change cancels a job for the old destination');
AdminNotificationChannels::save('telegram', array_replace($telegram, ['enabled' => '0', 'bot_token' => '']));

checkNotification(AdminNotificationChannels::save('email', $email) === null, 'Two email recipients save');
$emailOrder = $makeOrder('AT-QA-EMAIL', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($emailOrder);
$emailJobs = adminChannelJobs($confirmed, 'AT-QA-EMAIL');
checkNotification(array_column($emailJobs, 'recipient') === ['ops@example.test', 'finance@example.test'], 'Email-only event queues one row per recipient');
AppSettings::set(SmtpSettingsService::KEY_ENABLED, '1');
AppSettings::set(SmtpSettingsService::KEY_HOST, 'localhost');
AppSettings::set(SmtpSettingsService::KEY_FROM_EMAIL, 'sender@example.test');
AppSettings::set(SmtpSettingsService::KEY_AUTH_ENABLED, '0');
AppSettings::set(SmtpSettingsService::KEY_ENCRYPTION, 'none');
processWithSmtpPeer($emailJobs[0], 'smtp_test_peer_reject_rcpt');
processWithSmtpPeer($emailJobs[1], 'smtp_test_peer_success_dialog');
checkNotification(NotificationQueueService::adminRow((int) $emailJobs[0]['id'])['status'] === 'failed'
    && NotificationQueueService::adminRow((int) $emailJobs[1]['id'])['status'] === 'sent', 'Independent SMTP rows record one permanent rejection and one success');
checkNotification(!NotificationQueueService::adminRetry((int) $emailJobs[1]['id']), 'Successful email cannot be manually retried');

$removed = $makeOrder('AT-QA-REMOVED', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($removed);
$removedJobs = adminChannelJobs($confirmed, 'AT-QA-REMOVED');
AdminNotificationChannels::save('email', array_replace($email, ['recipients' => 'finance@example.test']));
processAdminChannelJob($removedJobs[0]);
AdminNotificationChannels::save('email', array_replace($email, ['enabled' => '0']));
processAdminChannelJob($removedJobs[1]);
checkNotification(NotificationQueueService::adminRow((int) $removedJobs[0]['id'])['status'] === 'cancelled'
    && NotificationQueueService::adminRow((int) $removedJobs[1]['id'])['status'] === 'cancelled', 'Removed recipient and disabled channel cancel pending email jobs');

AppSettings::set(PushAdminSettings::KEY_ENABLED, '1');
AppSettings::set(PushAdminSettings::KEY_DRY_RUN, '1');
AppSettings::set(PushAdminSettings::KEY_EVENTS_JSON, json_encode($events));
$firebase = $makeOrder('AT-QA-FIREBASE', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($firebase);
$firebaseJobs = adminChannelJobs($confirmed, 'AT-QA-FIREBASE');
checkNotification(array_column($firebaseJobs, 'channel') === ['push_admin'], 'Firebase-only mode keeps the existing push channel');
$pdo->exec("INSERT INTO firebase_projects (name, firebase_project_id, status, is_active_global, web_app_id, vapid_public_key)
    VALUES ('QA Firebase', 'qa-adm-notifications', 'active', 1, '1:1:web:qa', 'BDtestkey')");
$adminId = (int) $pdo->query('SELECT MIN(id) FROM admin_users')->fetchColumn();
$registration = PushTokenService::register('web', 'qaAdminFid0123456789abcd', 'granted', null, null, 'fid', $adminId);
checkNotification(!empty($registration['ok']), 'Firebase admin device registered');
processAdminChannelJob($firebaseJobs[0]);
checkNotification((int) $pdo->query("SELECT COUNT(*) FROM push_notification_logs WHERE status='dry_run'")->fetchColumn() === 1, 'Existing Firebase dry-run behavior preserved');

AdminNotificationChannels::save('telegram', array_replace($telegram, ['bot_token' => '']));
AdminNotificationChannels::save('email', $email);
$allOrder = $makeOrder('AT-QA-ALL', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($allOrder);
$allJobs = adminChannelJobs($confirmed, 'AT-QA-ALL');
checkNotification(array_column($allJobs, 'channel') === ['push_admin', 'telegram_admin', 'email', 'email'], 'All channels enabled creates four independent rows');

AppSettings::set(PushAdminSettings::KEY_ENABLED, '0');
$reminderOrder = $makeOrder('AT-QA-REMINDER', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($reminderOrder);
$pdo->exec('UPDATE push_admin_reminder_state SET next_reminder_at=NOW() WHERE subject_id=' . $reminderOrder);
$pdo->prepare("INSERT INTO customer_subscriptions (customer_id, subscription_number, plan_snapshot_json, status)
    VALUES (?, 'SUB-QA-REMINDERS', '{}', 'active')")->execute([$customer]);
$subId = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO subscription_delivery_days (customer_subscription_id, delivery_date, day_index)
    VALUES ({$subId}, CURRENT_DATE + INTERVAL 1 DAY, 1)");
runNotificationCronsTogether('process_admin_push_reminders.php');
$pending = adminChannelJobs(PushAdminNotificationService::EVENT_PENDING_PROCESSING, 'AT-QA-REMINDER');
$upcoming = adminChannelJobs(PushAdminNotificationService::EVENT_DELIVERY_UPCOMING);
checkNotification(count($pending) === 3 && count($upcoming) === 3
    && (int) $pdo->query('SELECT reminders_sent FROM push_admin_reminder_state WHERE subject_id=' . $reminderOrder)->fetchColumn() === 1,
    'Concurrent reminder crons enqueue one occurrence per destination with Firebase disabled');

$cancel = AdminOrderService::updateStatus($reminderOrder, 'cancelled', 'Cancelled in notification test');
checkNotification(!empty($cancel['ok']) && count(adminChannelJobs(PushAdminNotificationService::EVENT_ORDER_CANCELLED, 'AT-QA-REMINDER')) === 3, 'Real admin cancellation produces all enabled alerts');
foreach ($pending as $job) {
    processAdminChannelJob($job);
    checkNotification(NotificationQueueService::adminRow((int) $job['id'])['status'] === 'cancelled', 'Stale processing reminder cancelled before provider call');
}

$support = SupportTicketService::create($customer, 'other', 'Fixture subject', 'Fixture ticket body with customer-only detail.');
if (!empty($support['ok'])) {
    $ticketId = (int) $pdo->query('SELECT MAX(id) FROM support_tickets')->fetchColumn();
    $reply = SupportTicketService::customerReply($ticketId, $customer, 'Fixture reply with customer-only detail.');
    checkNotification(!empty($reply['ok']) && count(adminChannelJobs(PushAdminNotificationService::EVENT_SUPPORT_TICKET)) === 3
        && count(adminChannelJobs(PushAdminNotificationService::EVENT_SUPPORT_REPLY)) === 3,
        'Real support creation and reply route to all enabled destinations');
    $supportJob = adminChannelJobs(PushAdminNotificationService::EVENT_SUPPORT_REPLY)[0];
    checkNotification(!str_contains($supportJob['payload_json'], 'customer-only detail'), 'External support payload excludes private content');
} else {
    checkNotification(false, 'Support creation ' . ($support['message'] ?? 'failed'));
}

$pdo->prepare("INSERT INTO refund_requests (request_number, customer_id, order_id, reason_code, approved_amount_inr)
    VALUES ('REF-QA-100', ?, ?, 'order_cancelled', 100)")->execute([$customer, $reminderOrder]);
$refundId = (int) $pdo->lastInsertId();
AdminNotificationService::notifyOrderCancellationRefundRequired($refundId);
AdminNotificationService::notifyOrderCancellationRefundRequired($refundId);
checkNotification(count(adminChannelJobs(PushAdminNotificationService::EVENT_REFUND_REQUIRED)) === 3, 'Refund approval queues all enabled destinations once');

$pdo->exec("UPDATE notification_queue SET scheduled_at=NOW() + INTERVAL 1 DAY WHERE status='pending'");
AppSettings::set(PushAdminSettings::KEY_ENABLED, '1');
for ($i = 0; $i < 4; ++$i) {
    PushAdminNotificationService::enqueue('admin.test', 'admin.test.push', ['body' => 'Cron QA'], 'push_admin:cron-qa:' . $i);
}
putenv('NOTIFICATION_QUEUE_BATCH=2');
runNotificationCronsTogether('process_notification_queue.php');
putenv('NOTIFICATION_QUEUE_BATCH');
checkNotification((int) $pdo->query("SELECT COUNT(*) FROM notification_queue WHERE idempotency_key LIKE 'push_admin:cron-qa:%' AND status='sent'")->fetchColumn() === 4,
    'Two live queue processes claim four distinct dry-run jobs');
checkNotification((int) $pdo->query("SELECT COUNT(*) FROM push_notification_logs l JOIN notification_queue q ON q.id=l.notification_queue_id
    WHERE q.idempotency_key LIKE 'push_admin:cron-qa:%' AND l.status='dry_run'")->fetchColumn() === 4, 'Concurrent workers make one log per job');

$rsa = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($rsa, $privateKey);
$credentials = FirebaseCredentialManager::encryptForStorage([
    'type' => 'service_account', 'project_id' => 'qa-adm-notifications',
    'client_email' => 'qa@example.test', 'private_key' => $privateKey,
]);
$pdo->prepare("UPDATE firebase_projects SET service_account_encrypted=? WHERE firebase_project_id='qa-adm-notifications'")
    ->execute([$credentials]);
PushTokenService::register('web', 'qaAdminFid0123456789abce', 'granted', null, null, 'fid', $adminId);
FirebaseOAuth::$testHttpHandler = static fn () => [
    'ok' => true, 'status' => 200, 'json' => ['access_token' => 'mock-oauth', 'expires_in' => 3600],
];
$callsByDevice = [];
FirebaseFcmClient::$testHandler = static function (string $method, string $url, array $body) use (&$callsByDevice): array {
    $device = $body['message']['fid'];
    $callsByDevice[$device] = ($callsByDevice[$device] ?? 0) + 1;
    if (str_ends_with($device, 'abce') && $callsByDevice[$device] === 1) {
        return ['status' => 503, 'json' => ['error' => ['status' => 'UNAVAILABLE']]];
    }
    return ['status' => 200, 'json' => ['name' => 'projects/qa-adm-notifications/messages/123']];
};
AppSettings::set(PushAdminSettings::KEY_DRY_RUN, '0');
$liveReminder = $makeOrder('AT-QA-FCM-RETRY', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($liveReminder);
$pdo->exec('UPDATE push_admin_reminder_state SET next_reminder_at=NOW() WHERE subject_id=' . $liveReminder);
PushAdminNotificationService::processDueProcessingReminders();
$liveJobs = adminChannelJobs(PushAdminNotificationService::EVENT_PENDING_PROCESSING, 'AT-QA-FCM-RETRY');
$pushJob = $liveJobs[0];
processAdminChannelJob($pushJob);
checkNotification(NotificationQueueService::adminRow((int) $pushJob['id'])['status'] === 'pending'
    && count($liveJobs) === 4 && (int) $pdo->query('SELECT reminders_sent FROM push_admin_reminder_state WHERE subject_id=' . $liveReminder)->fetchColumn() === 1,
    'A retryable Firebase failure leaves sibling jobs and the reminder schedule independent');
$pdo->exec('UPDATE notification_queue SET scheduled_at=NOW(), next_retry_at=NOW() WHERE id=' . (int) $pushJob['id']);
processAdminChannelJob($pushJob);
checkNotification(($callsByDevice['qaAdminFid0123456789abcd'] ?? 0) === 1
    && ($callsByDevice['qaAdminFid0123456789abce'] ?? 0) === 2
    && NotificationQueueService::adminRow((int) $pushJob['id'])['status'] === 'sent',
    'Firebase retry sends only to the device that did not already succeed');

foreach (['dry_run' => 'AT-QA-DRY-REMINDER', 'no_devices' => 'AT-QA-NODEV-REMINDER'] as $mode => $number) {
    AppSettings::set(PushAdminSettings::KEY_DRY_RUN, $mode === 'dry_run' ? '1' : '0');
    if ($mode === 'no_devices') {
        $pdo->exec("UPDATE device_push_registrations SET status='invalid' WHERE admin_user_id IS NOT NULL");
    }
    $orderId = $makeOrder($number, 'confirmed', 'cod');
    NotificationDispatcher::orderConfirmed($orderId);
    $pdo->exec('UPDATE push_admin_reminder_state SET next_reminder_at=NOW() WHERE subject_id=' . $orderId);
    PushAdminNotificationService::processDueProcessingReminders();
    $reminders = adminChannelJobs(PushAdminNotificationService::EVENT_PENDING_PROCESSING, $number);
    processAdminChannelJob($reminders[0]);
    checkNotification(count($reminders) === 4
        && (int) $pdo->query('SELECT reminders_sent FROM push_admin_reminder_state WHERE subject_id=' . $orderId)->fetchColumn() === 1,
        'Telegram and email reminders queue and advance with Firebase in ' . $mode);
}
$pendingDue = $makeOrder('AT-QA-AGED-TELEGRAM', 'confirmed', 'cod');
NotificationDispatcher::orderConfirmed($pendingDue);
$telegramJob = adminChannelJobs($confirmed, 'AT-QA-AGED-TELEGRAM')[1];
$pdo->exec('UPDATE notification_queue SET scheduled_at=NOW() - INTERVAL 2 MINUTE WHERE id=' . (int) $telegramJob['id']);
checkNotification(NotificationQueueService::claimBatch(1) === [(int) $telegramJob['id']],
    'An aged Telegram row gets a turn ahead of fresh Firebase jobs');

$paymentPending = PushAdminNotificationService::EVENT_PAYMENT_PENDING;
checkNotification(PushAdminSettings::paymentPendingDelayMinutes() === 2, 'Payment pending delay defaults to two minutes');
$selectChannels = static function (array $channels) use ($telegram, $email, $paymentPending, $confirmed): void {
    AppSettings::set(PushAdminSettings::KEY_ENABLED, in_array('push_admin', $channels, true) ? '1' : '0');
    AppSettings::set(PushAdminSettings::KEY_EVENTS_JSON, json_encode([$paymentPending => true, $confirmed => true]));
    AdminNotificationChannels::save('telegram', array_replace($telegram, [
        'enabled' => in_array('telegram_admin', $channels, true), 'bot_token' => '',
        'events' => [$paymentPending => true, $confirmed => true],
    ]));
    AdminNotificationChannels::save('email', array_replace($email, [
        'enabled' => in_array('email', $channels, true), 'events' => [$paymentPending => true, $confirmed => true],
    ]));
};
$newOnlineOrder = static function (string $number, int $ageSeconds, bool $publish = true) use ($pdo, $makeOrder): array {
    $id = $makeOrder($number, 'pending_payment', 'simulate', 'pending', !$publish);
    $pdo->prepare('UPDATE orders SET created_at=DATE_SUB(NOW(),INTERVAL ? SECOND), payment_expires_at=DATE_ADD(NOW(),INTERVAL 25 MINUTE) WHERE id=?')
        ->execute([$ageSeconds, $id]);
    if (!$publish) {
        return [$id, 'pay_' . $number, null];
    }
    $init = PaymentService::initiateForOrder($id, $number, 100, '9700000001');
    if (empty($init['ok'])) {
        throw new RuntimeException('Online test attempt did not open: ' . ($init['error'] ?? 'unknown'));
    }

    return [$id, (string) $init['checkout']['idempotency_key'], (int) $init['payment_id']];
};
$captureForTest = static function (string $number, string $key): array {
    $enabled = (string) AppSettings::get(SmtpSettingsService::KEY_ENABLED);
    AppSettings::set(SmtpSettingsService::KEY_ENABLED, '0');
    try {
        return PaymentService::completePayment($number, 'simulate', 'p-' . $number, 'g-' . $number, 100, 'INR', $key);
    } finally {
        AppSettings::set(SmtpSettingsService::KEY_ENABLED, $enabled);
    }
};
$inboxForPayment = $pdo->prepare('SELECT * FROM admin_notifications WHERE idempotency_key=?');
$inboxRow = static function (int $id) use ($inboxForPayment): array|false {
    $inboxForPayment->execute(['admin:order.payment_pending:' . $id]);
    return $inboxForPayment->fetch(PDO::FETCH_ASSOC);
};
$telegramMessages = [];
PaymentHttp::$testHandler = static function (string $method, string $url, array $body) use (&$telegramMessages): array {
    if (str_starts_with($url, 'https://api.telegram.org/')) {
        $telegramMessages[] = $body['text'];
    }
    return ['ok' => true, 'status' => 200, 'json' => ['ok' => true, 'result' => ['message_id' => 7]]];
};
$firebaseMessages = [];
FirebaseFcmClient::$testHandler = static function (string $method, string $url, array $body) use (&$firebaseMessages): array {
    $firebaseMessages[] = $body['message']['data'];
    return ['status' => 200, 'json' => ['name' => 'projects/qa-adm-notifications/messages/456']];
};

$selectChannels(['telegram_admin']);
[$earlyId, $earlyKey] = $newOnlineOrder('AT-PEND-EARLY', 60);
PushAdminNotificationService::processPaymentPendingOrders();
checkNotification($inboxRow($earlyId) === false, 'Payment pending alert waits for the two-minute threshold');
$early = $captureForTest('AT-PEND-EARLY', $earlyKey);
$pdo->exec('UPDATE orders SET created_at=DATE_SUB(NOW(),INTERVAL 4 MINUTE) WHERE id=' . $earlyId);
PushAdminNotificationService::processPaymentPendingOrders();
checkNotification(!empty($early['ok']) && count(adminChannelJobs($confirmed, 'AT-PEND-EARLY')) === 1
    && adminChannelJobs($paymentPending, 'AT-PEND-EARLY') === [] && $inboxRow($earlyId) === false,
    'Payment capture before the delay sends only the confirmed admin event');

AppSettings::set(PushAdminSettings::KEY_PAYMENT_PENDING_DELAY, '4');
[$lateId, $lateKey] = $newOnlineOrder('AT-PEND-LATE', 180);
PushAdminNotificationService::processPaymentPendingOrders();
checkNotification($inboxRow($lateId) === false, 'Configured four-minute delay applies before enqueue');
AppSettings::set(PushAdminSettings::KEY_PAYMENT_PENDING_DELAY, '2');
runNotificationCronsTogether('process_admin_push_reminders.php');
$lateJobs = adminChannelJobs($paymentPending, 'AT-PEND-LATE');
$inbox = $inboxRow($lateId);
checkNotification(array_column($lateJobs, 'channel') === ['telegram_admin']
    && ($inbox['title'] ?? '') === PushAdminNotificationService::PAYMENT_PENDING_TITLE
    && str_contains((string) ($inbox['context_json'] ?? ''), PushAdminNotificationService::PAYMENT_PENDING_WARNING),
    'Concurrent cron runs create one payment pending inbox alert and one Telegram job');
$_SESSION['admin_user_id'] = $adminId;
$inboxItems = AdminNotificationService::listFilteredForCurrentAdmin('payment_pending')['rows'];
$recentItems = AdminNotificationService::recentForCurrentAdmin();
unset($_SESSION['admin_user_id']);
checkNotification(($inboxItems[0]['warning'] ?? '') === PushAdminNotificationService::PAYMENT_PENDING_WARNING
    && ($recentItems[0]['event_kind'] ?? '') === 'payment_pending'
    && str_ends_with($recentItems[0]['href'] ?? '', '/admin/orders/view.php?id=' . $lateId),
    'Inbox and bell expose the warning and the authenticated order route');
checkNotification((int) $pdo->query("SELECT COUNT(*) FROM push_admin_reminder_state WHERE subject_id={$lateId}")->fetchColumn() === 0,
    'Pending payment never starts the processing reminder');
processAdminChannelJob($lateJobs[0]);
processAdminChannelJob($lateJobs[0]);
checkNotification(count($telegramMessages) === 1 && str_contains($telegramMessages[0] ?? '', 'View Pending Order:')
    && str_contains($telegramMessages[0] ?? '', PushAdminNotificationService::PAYMENT_PENDING_WARNING),
    'Telegram sends the warning and order link once');
$repeat = PaymentService::initiateForOrder($lateId, 'AT-PEND-LATE', 100, '9700000001');
PushAdminNotificationService::processPaymentPendingOrders();
$late = $captureForTest('AT-PEND-LATE', (string) ($repeat['checkout']['idempotency_key'] ?? $lateKey));
$confirmedLate = adminChannelJobs($confirmed, 'AT-PEND-LATE');
processAdminChannelJob($confirmedLate[0]);
checkNotification(!empty($repeat['ok']) && !empty($late['ok'])
    && count(adminChannelJobs($paymentPending, 'AT-PEND-LATE')) === 1 && count($confirmedLate) === 1
    && str_contains($telegramMessages[1] ?? '', 'Order confirmed')
    && !str_contains($telegramMessages[1] ?? '', PushAdminNotificationService::PAYMENT_PENDING_WARNING),
    'A repeat payment attempt does not duplicate the pending alert and later capture still sends confirmation');

$selectChannels(['email']);
[$emailId] = $newOnlineOrder('AT-PEND-EMAIL', 180);
PushAdminNotificationService::processPaymentPendingOrders();
$emailPending = adminChannelJobs($paymentPending, 'AT-PEND-EMAIL');
foreach ($emailPending as $job) {
    processWithSmtpPeer($job, 'smtp_test_peer_success_dialog');
}
checkNotification(count($emailPending) === 2 && array_column($emailPending, 'channel') === ['email','email']
    && NotificationQueueService::adminRow((int) $emailPending[0]['id'])['status'] === 'sent'
    && NotificationQueueService::adminRow((int) $emailPending[1]['id'])['status'] === 'sent',
    'Email-only mode sends one pending alert per configured address');
$emailModel = NotificationQueueAdminDetailService::viewModel((int) $emailPending[0]['id']);
checkNotification(str_contains($emailModel['email']['text'] ?? '', PushAdminNotificationService::PAYMENT_PENDING_WARNING)
    && str_contains($emailModel['email']['html'] ?? '', '#fef3c7'), 'Email records the plain-text warning and amber HTML design');

$selectChannels(['push_admin']);
$pdo->exec("UPDATE device_push_registrations SET status='active' WHERE admin_user_id IS NOT NULL");
[$firebaseId] = $newOnlineOrder('AT-PEND-FIREBASE', 180);
PushAdminNotificationService::processPaymentPendingOrders();
$pushPending = adminChannelJobs($paymentPending, 'AT-PEND-FIREBASE');
processAdminChannelJob($pushPending[0]);
checkNotification(array_column($pushPending, 'channel') === ['push_admin'] && count($firebaseMessages) === 2
    && str_contains($firebaseMessages[0]['body'] ?? '', PushAdminNotificationService::PAYMENT_PENDING_WARNING)
    && ($firebaseMessages[0]['title'] ?? '') === PushAdminNotificationService::PAYMENT_PENDING_TITLE
    && ($firebaseMessages[0]['business_event_id'] ?? '') === $paymentPending . ':order:' . $firebaseId,
    'Firebase-only mode uses a separate event identity and sends the warning per device');

$selectChannels([]);
[$inboxOnlyId] = $newOnlineOrder('AT-PEND-INBOX', 180);
PushAdminNotificationService::processPaymentPendingOrders();
checkNotification($inboxRow($inboxOnlyId) !== false && adminChannelJobs($paymentPending, 'AT-PEND-INBOX') === [],
    'The inbox records pending payment even when all external event switches are off');

$selectChannels(['push_admin','telegram_admin','email']);
[$draft] = $newOnlineOrder('AT-PEND-DRAFT', 180, false);
[$failedId, $failedKey] = $newOnlineOrder('AT-PEND-FAILED', 180);
[$expiredId] = $newOnlineOrder('AT-PEND-EXPIRED', 180);
[$cancelledId] = $newOnlineOrder('AT-PEND-CANCELLED', 180);
[$settledId, $settledKey] = $newOnlineOrder('AT-PEND-SETTLED', 180);
[$closedSessionId, , $closedPaymentId] = $newOnlineOrder('AT-PEND-CLOSED', 180);
PushAdminNotificationService::processPaymentPendingOrders();
checkNotification($inboxRow($draft) === false && adminChannelJobs($paymentPending, 'AT-PEND-DRAFT') === [],
    'An unpublished gateway attempt produces no alert');
$failure = PaymentService::markPaymentFailed('AT-PEND-FAILED', $failedKey, 'Test gateway decline');
$cancel = AdminOrderService::updateStatus($cancelledId, 'cancelled', 'Test cancellation');
$paid = $captureForTest('AT-PEND-SETTLED', $settledKey);
$pdo->exec('UPDATE orders SET payment_expires_at=NOW() WHERE id=' . $expiredId);
PaymentSlotHoldService::storeSessionExpiryOnPayment($pdo, $closedPaymentId, DeliveryConfig::now()->modify('-1 second'));
checkNotification(!empty($failure['ok']) && !empty($cancel['ok']) && !empty($paid['ok']), 'Real failure, cancellation and capture paths succeed');
foreach (['FAILED', 'EXPIRED', 'CANCELLED', 'SETTLED', 'CLOSED'] as $condition) {
    $jobs = adminChannelJobs($paymentPending, 'AT-PEND-' . $condition);
    $cancelled = 0;
    foreach ($jobs as $job) {
        processAdminChannelJob($job);
        $row = NotificationQueueService::adminRow((int) $job['id']);
        $cancelled += (int) ($row['status'] === 'cancelled' && $row['error_code'] === 'payment_no_longer_pending');
    }
    checkNotification($cancelled === 4, "Queued pending alert is cancelled across all destinations after {$condition}");
}
checkNotification(count($telegramMessages) === 2 && count($firebaseMessages) === 2,
    'Suppressed jobs did not reach Telegram or Firebase transports');

$previewDirectory = getenv('APNI_PENDING_PREVIEW_DIRECTORY');
if (is_string($previewDirectory) && is_dir($previewDirectory)) {
    $preview = NotificationTemplateVariables::samplePreviewPayload($paymentPending);
    $preview['details_url'] = 'https://example.test/admin/orders/view.php?id=101';
    $template = NotificationTemplateRepository::findByKey('admin.order.payment_pending.email');
    $emailPreview = NotificationTemplateRenderer::renderForChannel($template, $preview);
    file_put_contents($previewDirectory . '/email-preview.html', $emailPreview['html']);
    file_put_contents($previewDirectory . '/telegram-preview.txt', AdminNotificationChannels::telegramText($preview) . PHP_EOL);
    $firebasePreview = $firebaseMessages[0];
    file_put_contents($previewDirectory . '/firebase-preview.txt',
        $firebasePreview['title'] . "\n\n" . $firebasePreview['body'] . "\n" . $firebasePreview['click_url'] . "\n");
    $item = [
        'id' => 1, 'event_kind' => 'payment_pending', 'href' => $preview['details_url'],
        'title' => $preview['title'], 'warning' => $preview['warning'],
        'body' => 'Order ' . $preview['reference'] . ' · ' . $preview['details'] . ' · Created ' . $preview['event_date'],
        'relative_time' => 'just now',
    ];
    ob_start();
    require APNI_TOKRI_ROOT . '/includes/partials/admin/notification-card.php';
    $card = ob_get_clean();
    file_put_contents($previewDirectory . '/inbox-preview.html',
        '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>Admin inbox preview</title><link rel="stylesheet" href="../../assets/css/apni-tokri.css">'
        . '<main style="max-width:42rem;margin:2rem auto;padding:1rem;"><h1>Admin inbox</h1>' . $card . '</main></html>');
}

$pdo->exec("UPDATE notification_templates SET subject='QA existing confirmation subject' WHERE template_key='admin.order.confirmed.email'");
$previousMigration = disposable_apply_migration_file(
    $pdo, (string) App::config()['database']['name'], APNI_TOKRI_ROOT . '/database/migrations/1.64.0_admin_notification_channels.sql'
);
checkNotification(!empty($previousMigration['ok'])
    && NotificationTemplateRepository::findByKey('admin.order.confirmed.email')['subject'] === 'QA existing confirmation subject',
    'The existing 1.64 migration still preserves the customized confirmed template');
$pdo->exec("UPDATE notification_templates SET subject='QA customized subject' WHERE template_key='admin.order.payment_pending.email'");
$migration = disposable_apply_migration_file($pdo, (string) App::config()['database']['name'], APNI_TOKRI_ROOT . '/database/migrations/1.65.0_admin_payment_pending_notification.sql');
checkNotification(!empty($migration['ok']) && PushAdminSettings::adminPushEnabled() && AdminNotificationChannels::hasBotToken()
    && NotificationTemplateRepository::findByKey('admin.order.payment_pending.email')['subject'] === 'QA customized subject'
    && NotificationTemplateRepository::findByKey('admin.order.confirmed.email')['subject'] === 'QA existing confirmation subject'
    && Install::installedSchemaVersion() === Install::SCHEMA_VERSION,
    'The 1.65 migration preserves settings, tokens, and customized pending and confirmed templates');

echo "Admin notification channels passed={$passed} failed={$failed}\n";
exit($failed === 0 ? 0 : 1);
