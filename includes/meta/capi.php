<?php

declare(strict_types=1);

/** Durable Meta event outbox. Only the CLI worker delivers queued events. */
final class MetaCapi
{
    public const GRAPH_API_VERSION = 'v26.0';
    private const HTTP_TIMEOUT = 5;
    private const LEASE_SECONDS = 120;
    private const BROWSER_MINUTES = 30;
    private static ?bool $tableReady = null;
    private static ?bool $partnerTableReady = null;

    public static function tableReady(): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        try {
            if (Install::isSchemaReady()) {
                Install::ensureConnection();
                Database::pdo()->query('SELECT tracking_mode, browser_claimed_at FROM meta_capi_events LIMIT 0');
                Database::pdo()->query('SELECT grant_id FROM meta_marketing_consent LIMIT 0');
                return self::$tableReady = true;
            }
        } catch (Throwable $e) {
            // Both parts of the migration are required before tracking starts.
        }

        return self::$tableReady = false;
    }

    public static function partnerTableReady(): bool
    {
        if (self::$partnerTableReady === null) {
            self::$partnerTableReady = false;
            try {
                if (self::tableReady()) {
                    $pdo = Database::pdo();
                    $pdo->query('SELECT partner_creator_id FROM meta_capi_events LIMIT 0');
                    $pdo->query('SELECT meta_consent_grant, meta_consent_expires_at FROM partner_creators LIMIT 0');
                    MetaPartnerEvents::configuration($pdo);
                    self::$partnerTableReady = true;
                }
            } catch (Throwable $e) {
                // The Website outbox also works before the Partner Hub migration is applied.
            }
        }
        return self::$partnerTableReady;
    }

    /** Context exists only for an approved destination and an explicit account grant. */
    public static function checkoutTrackingSnapshot(): ?string
    {
        try {
            if (!self::tableReady() || (!MetaAdsSettings::pixelReady() && !MetaAdsSettings::capiDestinationReady())) {
                return null;
            }
            $customer = CustomerAuth::id();
            $grant = $customer !== null ? MetaConsent::purchaseGrant($customer) : null;
            if ($grant === null) {
                return null;
            }
            $snapshot = [
                'grant' => $grant,
                'context_time' => time(),
                'mode' => MetaAdsSettings::mode(),
                'environment' => MetaAdsSettings::environment(),
                'dataset' => MetaAdsSettings::capiDestinationReady()
                    ? MetaAdsSettings::effectiveDatasetId() : MetaAdsSettings::pixelId(),
                'test_code' => MetaAdsSettings::testEventCode(),
            ];
            if (MetaAdsSettings::capiDestinationReady()) {
                $snapshot['ua'] = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512);
            }
            return json_encode(['meta_tracking' => $snapshot], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            error_log('Meta checkout tracking context is unavailable.');
            return null;
        }
    }

    public static function refreshCheckoutSnapshot(int $orderId): void
    {
        try {
            if (!self::tableReady()) {
                return;
            }
            $snapshot = self::checkoutTrackingSnapshot();
            $pdo = Database::pdo();
            if ($snapshot === null) {
                $pdo->prepare("UPDATE orders SET admin_meta_json = JSON_REMOVE(admin_meta_json, '$.meta_tracking')
                    WHERE id = ? AND payment_status IN ('pending','failed')
                    AND JSON_CONTAINS_PATH(admin_meta_json, 'one', '$.meta_tracking')")->execute([$orderId]);
                return;
            }
            $pdo->prepare("UPDATE orders SET admin_meta_json = JSON_SET(COALESCE(admin_meta_json, JSON_OBJECT()),
                '$.meta_tracking', CAST(? AS JSON))
                WHERE id = ? AND payment_status IN ('pending','failed')")
                ->execute([json_encode(json_decode($snapshot, true)['meta_tracking']), $orderId]);
        } catch (Throwable $e) {
            error_log('Meta checkout tracking context could not be refreshed.');
        }
    }

    /** Compare payment initiation evidence with the verified capture context. */
    public static function paymentMatchesMode(string $mode, string $gateway, ?string $recorded, string $verified): bool
    {
        if (!in_array($gateway, ['cashfree', 'razorpay'], true) || $recorded === null || $recorded !== $verified) {
            return false;
        }
        return $mode === 'production' ? $verified === 'production'
            : $mode === 'test' && $verified === ($gateway === 'cashfree' ? 'sandbox' : 'test');
    }

    /** Called only from the paid transaction, after the authoritative capture update. */
    public static function enqueuePurchase(
        PDO $pdo, array $order, array $items, array $payment, ?string $recorded, string $verified
    ): void {
        try {
            if (!self::tableReady() || ($order['order_source'] ?? '') !== 'storefront') {
                return;
            }
            $snapshot = json_decode((string) ($order['admin_meta_json'] ?? ''), true)['meta_tracking'] ?? null;
            if (!is_array($snapshot)) {
                return;
            }
            // Drop order context once used, including when this capture is ineligible.
            $pdo->prepare("UPDATE orders SET admin_meta_json = JSON_REMOVE(admin_meta_json, '$.meta_tracking')
                WHERE id = ?")->execute([(int) $order['id']]);

            $mode = MetaAdsSettings::mode();
            $environment = MetaAdsSettings::environment();
            $send = MetaAdsSettings::capiDestinationReady();
            $dataset = $send ? MetaAdsSettings::effectiveDatasetId() : MetaAdsSettings::pixelId();
            $code = MetaAdsSettings::testEventCode();
            $grant = (string) ($snapshot['grant'] ?? '');
            $customer = (int) ($order['customer_id'] ?? 0);
            if (!$send && !MetaAdsSettings::pixelReady()) {
                return;
            }
            if (($snapshot['dataset'] ?? null) !== $dataset || ($snapshot['mode'] ?? null) !== $mode
                || ($snapshot['environment'] ?? null) !== $environment || ($snapshot['test_code'] ?? null) !== $code
                || !self::paymentMatchesMode($mode, (string) $payment['gateway'], $recorded, $verified)
                || !MetaConsent::grantIsCurrent($pdo, $customer, $grant)) {
                return;
            }

            $number = (string) $order['order_number'];
            $purchase = self::purchaseData($order, $items);
            if ($number === '' || !$purchase['contents']) {
                return;
            }
            $eventId = MetaPixel::purchaseEventId($number);
            $event = $send ? self::buildEvent($pdo, $order, $purchase, $eventId, (string) ($snapshot['ua'] ?? '')) : null;
            $missingContext = $send && $event === null;
            $status = $event !== null ? 'pending' : ($missingContext ? 'failed' : 'browser_only');
            $error = $missingContext ? 'Required checkout context was unavailable.' : null;
            $pdo->prepare(
                "INSERT INTO meta_capi_events
                 (event_id, order_id, order_number, customer_id, payload_json, status, tracking_mode,
                  tracking_environment, dataset_id, test_event_code, payment_id, consent_grant_id, browser_data,
                  last_error, tracking_failure_at, tracking_failure_reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? IS NULL, NULL, NOW()), ?)
                 ON DUPLICATE KEY UPDATE id = id"
            )->execute([
                $eventId, (int) $order['id'], $number, $customer,
                json_encode($event ?? ['scrubbed' => $status], JSON_THROW_ON_ERROR),
                $status, $mode, $environment, $dataset, $code,
                (int) $payment['id'], $grant,
                MetaAdsSettings::pixelReady() ? json_encode($purchase, JSON_THROW_ON_ERROR) : null,
                $error, $error, $error,
            ]);
        } catch (Throwable $e) {
            // A database deadlock can roll back the encompassing payment transaction.
            if (!$pdo->inTransaction()) {
                throw $e;
            }
            error_log('Meta Purchase event could not be queued.');
            AuditLog::write('meta.capi.enqueue_failed', 'orders', null, ['reason' => 'Outbox write failed.']);
        }
    }

    private static function purchaseData(array $order, array $items): array
    {
        $contents = [];
        foreach ($items as $item) {
            $id = MetaPixel::orderItemContentId($item);
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($id !== '' && $quantity > 0) {
                $contents[] = ['id' => $id, 'quantity' => $quantity, 'item_price' => (float) $item['unit_price']];
            }
        }
        return [
            'content_type' => 'product',
            'content_ids' => array_values(array_unique(array_column($contents, 'id'))),
            'contents' => $contents,
            'num_items' => array_sum(array_column($contents, 'quantity')),
            'value' => round((float) $order['grand_total'], 2),
            'currency' => MetaPixel::CURRENCY,
        ];
    }

    private static function buildEvent(PDO $pdo, array $order, array $purchase, string $eventId, string $ua): ?array
    {
        if ($ua === '' || parse_url(App::baseUrl(), PHP_URL_SCHEME) !== 'https') {
            return null;
        }
        $stmt = $pdo->prepare('SELECT email, mobile FROM customers WHERE id = ?');
        $stmt->execute([(int) $order['customer_id']]);
        $customer = $stmt->fetch() ?: [];
        $data = ['client_user_agent' => $ua];
        $phone = Validation::normalizeMobileIndia((string) ($customer['mobile'] ?? ''));
        if ($phone !== null) {
            $data['ph'] = [hash('sha256', '91' . $phone)];
        }
        $email = strtolower(trim((string) ($customer['email'] ?? '')));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $data['em'] = [hash('sha256', $email)];
        }
        if (count($data) < 2) {
            return null;
        }

        return [
            'event_name' => 'Purchase',
            'event_time' => time(),
            'event_id' => $eventId,
            'action_source' => 'website',
            'event_source_url' => App::baseUrl() . '/order',
            'user_data' => $data,
            'custom_data' => $purchase,
        ];
    }

    /** Shared browser and worker check against the original captured payment. */
    private static function currentPurchase(PDO $pdo, array $row): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT o.id, o.grand_total, p.gateway, p.metadata_json
             FROM orders o JOIN payments p ON p.order_id = o.id AND p.id = ?
             WHERE o.id = ? AND o.customer_id = ? AND o.order_source = 'storefront'
               AND o.payment_status = 'paid' AND o.status NOT IN ('cancelled', 'refunded')
               AND p.status = 'captured' AND p.captured_at IS NOT NULL AND p.gateway_payment_id <> ''
               AND p.currency = 'INR' AND p.amount_refunded_inr = 0 AND ABS(p.amount - o.grand_total) <= 0.02"
        );
        $stmt->execute([$row['payment_id'], $row['order_id'], $row['customer_id']]);
        $order = $stmt->fetch();
        if (!$order) {
            return null;
        }
        $mode = (string) (json_decode((string) $order['metadata_json'], true)['payment_environment'] ?? '');
        return self::paymentMatchesMode($row['tracking_mode'], $order['gateway'], $mode, $mode) ? $order : null;
    }

    public static function rememberBrowserCheckout(string $orderNumber): void
    {
        if (MetaPixel::browserAllowedNow()) {
            $_SESSION['meta_browser_checkout'] = ['order' => $orderNumber, 'until' => time() + 3600];
        }
    }

    /** One short-lived opportunity in the checkout browser, backed by a durable claim. */
    public static function claimBrowserPurchase(string $orderNumber, int $customerId): ?array
    {
        $browser = $_SESSION['meta_browser_checkout'] ?? [];
        if (($browser['order'] ?? null) !== $orderNumber || ($browser['until'] ?? 0) < time()
            || !MetaPixel::browserAllowedNow() || !self::tableReady()) {
            return null;
        }
        unset($_SESSION['meta_browser_checkout']);
        try {
            return Database::transaction(static function (PDO $pdo) use ($orderNumber, $customerId): ?array {
                $mode = MetaAdsSettings::mode();
                $env = MetaAdsSettings::environment();
                $browserDataset = MetaAdsSettings::browserPixelId();
                if (!in_array($mode, ['production', 'test'], true) || $env === null || $browserDataset === null) {
                    return null;
                }
                $stmt = $pdo->prepare(
                    "SELECT * FROM meta_capi_events WHERE event_id = ? AND customer_id = ?
                     AND tracking_mode = ? AND tracking_environment = ? AND dataset_id = ?
                     AND browser_claimed_at IS NULL AND browser_data IS NOT NULL
                     AND status NOT IN ('quarantined','suppressed')
                     AND created_at > NOW() - INTERVAL " . self::BROWSER_MINUTES . " MINUTE"
                );
                $stmt->execute([MetaPixel::purchaseEventId($orderNumber), $customerId, $mode, $env, $browserDataset]);
                $row = $stmt->fetch();
                $grant = MetaConsent::purchaseGrant($customerId);
                if (!$row || $grant === null || $grant !== $row['consent_grant_id']
                    || self::currentPurchase($pdo, $row) === null) {
                    return null;
                }
                $data = json_decode((string) $row['browser_data'], true);
                if (!is_array($data) || empty($data['contents'])) {
                    return null;
                }
                $claim = $pdo->prepare("UPDATE meta_capi_events SET browser_claimed_at = NOW(), browser_data = NULL
                    WHERE id = ? AND browser_claimed_at IS NULL AND browser_data IS NOT NULL
                      AND status NOT IN ('quarantined','suppressed')");
                $claim->execute([$row['id']]);

                return $claim->rowCount() === 1 ? $data : null;
            });
        } catch (Throwable $e) {
            error_log('Meta browser Purchase is unavailable.');
            return null;
        }
    }

    /** Worker and settings writes share this lock for the send boundary. */
    public static function dispatchLock(PDO $pdo, bool $acquire, int $seconds = 0): bool
    {
        $name = 'meta-capi-dispatch:' . substr(hash('sha256', AppEnvironment::databaseName()), 0, 32);
        $stmt = $pdo->prepare($acquire ? 'SELECT GET_LOCK(?, ?)' : 'SELECT RELEASE_LOCK(?)');
        $stmt->execute($acquire ? [$name, $seconds] : [$name]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public static function processDue(int $limit = 10): array
    {
        if (PHP_SAPI !== 'cli' || !self::tableReady()) {
            throw new RuntimeException('Meta worker requires CLI and the tracking migration.');
        }
        $counts = ['sent' => 0, 'failed' => 0, 'suppressed' => 0, 'quarantined' => 0, 'skipped' => 0];
        $pdo = Database::pdo();
        $deadline = hrtime(true) + 20_000_000_000;
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 2');
        self::sweepRetention($pdo);
        $rows = $pdo->query(
            "SELECT id FROM meta_capi_events WHERE (status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()))
                OR (status = 'failed' AND attempts < max_attempts AND next_attempt_at <= NOW())
                OR (status = 'processing' AND (processing_started_at IS NULL
                    OR processing_started_at < NOW() - INTERVAL " . self::LEASE_SECONDS . " SECOND))
             ORDER BY id LIMIT " . max(1, min(20, $limit))
        )->fetchAll(PDO::FETCH_COLUMN);

        foreach ($rows as $id) {
            if (hrtime(true) + self::HTTP_TIMEOUT * 1_000_000_000 >= $deadline || !self::dispatchLock($pdo, true)) {
                break;
            }
            try {
                AppSettings::resetCache();
                $counts[self::processOne($pdo, (int) $id)]++;
            } finally {
                self::dispatchLock($pdo, false);
            }
        }
        AppSettings::set('meta.worker_last_run', date('c'));

        return $counts;
    }

    private static function processOne(PDO $pdo, int $id): string
    {
        $token = bin2hex(random_bytes(16));
        $claim = $pdo->prepare(
            "UPDATE meta_capi_events SET status = 'processing', worker_token = ?, processing_started_at = NOW()
             WHERE id = ? AND ((status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()))
                OR (status = 'failed' AND attempts < max_attempts AND next_attempt_at <= NOW())
                OR (status = 'processing' AND (processing_started_at IS NULL
                    OR processing_started_at < NOW() - INTERVAL " . self::LEASE_SECONDS . " SECOND)))"
        );
        $claim->execute([$token, $id]);
        if ($claim->rowCount() !== 1) {
            return 'skipped';
        }

        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return Database::transaction(static function (PDO $pdo) use ($id, $token): string {
            $stmt = $pdo->prepare('SELECT * FROM meta_capi_events WHERE id = ? AND worker_token = ?');
            $stmt->execute([$id, $token]);
            $row = $stmt->fetch();
            if (!$row) {
                return 'skipped';
            }
            if (($row['partner_creator_id'] ?? null) !== null) {
                return self::processPartner($pdo, $row);
            }
            if (!MetaAdsSettings::destinationAllowed((string) $row['tracking_mode'], $row['dataset_id'], $row['test_event_code'])
                || $row['tracking_environment'] !== MetaAdsSettings::environment()) {
                return self::finish($pdo, $row, 'quarantined', 'Event destination could not be verified for this environment.');
            }
            if (!MetaConsent::grantIsCurrent($pdo, (int) $row['customer_id'], (string) $row['consent_grant_id'], true)) {
                return self::finish($pdo, $row, 'suppressed', 'Marketing consent is unavailable or withdrawn.');
            }
            // A disabled mode holds matching rows. A changed destination can never inherit old events.
            if (MetaAdsSettings::mode() !== 'disabled' &&
                ($row['tracking_mode'] !== MetaAdsSettings::mode()
                 || $row['dataset_id'] !== MetaAdsSettings::effectiveDatasetId()
                 || $row['test_event_code'] !== MetaAdsSettings::testEventCode())) {
                return self::finish($pdo, $row, 'quarantined', 'Configured destination or test code changed.');
            }
            if (!MetaAdsSettings::capiDestinationReady()) {
                return self::finish($pdo, $row, 'pending', null, 300, false);
            }
            $credential = MetaAdsSettings::credential();
            $access = $credential['value'];
            if ($access === null) {
                return self::finish($pdo, $row, 'failed', 'The encrypted access token is unavailable.', 300, false);
            }
            if (self::currentPurchase($pdo, $row) === null) {
                return self::finish($pdo, $row, 'suppressed', 'The payment or order is no longer eligible.');
            }
            if ($row['browser_claimed_at'] !== null && strtotime($row['browser_claimed_at']) < time() - 47 * 3600) {
                return self::finish($pdo, $row, 'suppressed', 'The browser deduplication window has elapsed.');
            }
            $event = json_decode((string) $row['payload_json'], true);
            if (($event['event_name'] ?? null) !== 'Purchase' || ($event['event_id'] ?? null) !== $row['event_id']
                || (int) ($event['event_time'] ?? 0) <= time() - 7 * 86400) {
                return self::finish($pdo, $row, 'failed', 'Event payload is unavailable or outside the delivery window.');
            }
            return self::deliver($pdo, $row, $access, $event);
        });
    }

    private static function processPartner(PDO $pdo, array $row): string
    {
        if (!self::partnerTableReady() || $row['dataset_id'] !== MetaPartnerEvents::DATASET_ID
            || $row['tracking_mode'] !== 'production' || $row['tracking_environment'] !== 'production'
            || MetaAdsSettings::environment() !== 'production' || $row['test_event_code'] !== null) {
            return self::finish($pdo, $row, 'quarantined', 'Partner event destination could not be verified.');
        }
        if (!MetaPartnerEvents::grantIsCurrent($pdo, (int) $row['partner_creator_id'], (string) $row['consent_grant_id'], true)) {
            return self::finish($pdo, $row, 'suppressed', 'Marketing consent is unavailable or withdrawn.');
        }
        $event = json_decode((string) $row['payload_json'], true);
        if (!is_array($event) || !MetaPartnerEvents::validEvent($row, $event) || ($event['event_id'] ?? null) !== $row['event_id']
            || (int) ($event['event_time'] ?? 0) <= time() - 47 * 3600) {
            return self::finish($pdo, $row, 'failed', 'Partner event is invalid or outside the delivery window.');
        }
        if (!MetaPartnerEvents::enabled(MetaPartnerEvents::configuration($pdo), MetaAdsSettings::KEY_CAPI_ENABLED)) {
            return self::finish($pdo, $row, 'pending', null, 300, false);
        }
        $access = MetaAdsSettings::credential(MetaAdsSettings::PARTNER)['value'];
        if ($access === null) {
            return self::finish($pdo, $row, 'failed', 'The encrypted access token is unavailable.', 300, false);
        }
        return self::deliver($pdo, $row, $access, $event);
    }

    private static function deliver(PDO $pdo, array $row, string $access, array $event): string
    {
        [$accepted, $retryable, $message] = self::sendEvent($row['dataset_id'], $access, $row['test_event_code'], $event);
        if ($accepted) {
            return self::finish($pdo, $row, 'sent', null);
        }
        $delay = $retryable ? min(3600, 60 * (2 ** min(6, (int) $row['attempts']))) : null;
        if ($retryable && $message === 'Meta rate limit reached.') {
            $delay = max(300, (int) $delay);
        }
        return self::finish($pdo, $row, 'failed', $message, $delay);
    }

    public static function sendEvent(string $dataset, string $access, ?string $testCode, array $event): array
    {
        try {
            $body = ['data' => [$event]];
            if ($testCode !== null) {
                $body['test_event_code'] = $testCode;
            }
            $response = PaymentHttp::request('POST',
                'https://graph.facebook.com/' . self::GRAPH_API_VERSION . '/' . $dataset . '/events',
                $body, ['Authorization: Bearer ' . $access], null, null, self::HTTP_TIMEOUT);
            return self::classifyResponse($response);
        } catch (Throwable $e) {
            return [false, true, 'Transport failure or timeout.'];
        }
    }

    /** Fixed diagnostic text keeps remote errors, payloads and secrets out of logs and admin. */
    public static function classifyResponse(array $response): array
    {
        $status = (int) ($response['status'] ?? 0);
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];
        $error = $json['error'] ?? null;
        $code = (int) ($error['code'] ?? 0);
        if ($status >= 200 && $status < 300 && $error === null && ($json['events_received'] ?? null) === 1) {
            return [true, false, null];
        }
        if ($code === 190 || $status === 401 || $status === 403) {
            return [false, false, 'Meta rejected the access token or dataset permissions.'];
        }
        if ($status === 429 || in_array($code, [4, 17, 32, 613], true)) {
            return [false, true, 'Meta rate limit reached.'];
        }
        if ($status === 0) {
            return [false, true, 'Transport failure or timeout.'];
        }
        if ($status >= 500 || ($error['is_transient'] ?? false) === true || in_array($code, [1, 2], true)) {
            return [false, true, 'Meta is temporarily unavailable.'];
        }
        if ($status >= 200 && $status < 300 && $error === null) {
            return [false, true, ($json['events_received'] ?? null) === 0
                ? 'Meta accepted zero events.' : 'Meta acceptance could not be verified.'];
        }
        return [false, false, 'Meta rejected the event.'];
    }

    private static function finish(
        PDO $pdo, array $row, string $status, ?string $message, ?int $delay = null, bool $attempted = true
    ): string {
        $attempts = (int) $row['attempts'] + (int) $attempted;
        $retry = $delay !== null && $attempts < (int) $row['max_attempts'];
        $discardBrowser = in_array($status, ['quarantined', 'suppressed'], true);
        $pdo->prepare(
            "UPDATE meta_capi_events SET status = ?, attempts = ?, next_attempt_at = ?, last_error = ?,
                sent_at = IF(? = 'sent', NOW(), sent_at),
                tracking_failure_at = IF(? = 'failed', NOW(), tracking_failure_at),
                tracking_failure_reason = IF(? = 'failed', ?, tracking_failure_reason),
                browser_data = IF(? = 1, NULL, browser_data),
                payload_json = IF(? = 1, payload_json, JSON_OBJECT('scrubbed', ?)),
                worker_token = NULL, processing_started_at = NULL
             WHERE id = ? AND worker_token = ?"
        )->execute([
            $status, $attempts, $retry ? date('Y-m-d H:i:s', time() + $delay) : null,
            $message, $status, $status, $status, $message, (int) $discardBrowser, (int) $retry,
            $status, $row['id'], $row['worker_token'],
        ]);
        return $status;
    }

    private static function sweepRetention(PDO $pdo): void
    {
        $pdo->exec("UPDATE meta_capi_events SET status = 'failed', next_attempt_at = NULL,
            last_error = 'Event delivery window expired.', tracking_failure_at = NOW(),
            tracking_failure_reason = 'Event delivery window expired.', browser_data = NULL,
            payload_json = JSON_OBJECT('scrubbed', 'expired'), worker_token = NULL, processing_started_at = NULL
            WHERE created_at <= NOW() - INTERVAL 7 DAY
              AND (status IN ('pending','failed') OR (status = 'processing'
                   AND (processing_started_at IS NULL OR processing_started_at < NOW() - INTERVAL " . self::LEASE_SECONDS . " SECOND)))
              AND JSON_EXTRACT(payload_json, '$.scrubbed') IS NULL LIMIT 200");
        $pdo->exec("UPDATE meta_capi_events SET browser_data = NULL
            WHERE browser_data IS NOT NULL AND created_at <= NOW() - INTERVAL " . self::BROWSER_MINUTES . " MINUTE LIMIT 200");
        $pdo->exec("UPDATE orders SET admin_meta_json = JSON_REMOVE(admin_meta_json, '$.meta_tracking')
            WHERE meta_checkout_context_at <= UNIX_TIMESTAMP() - 86400 LIMIT 200");
    }

    public static function stats(string $channel = MetaAdsSettings::WEBSITE): array
    {
        $partner = $channel === MetaAdsSettings::PARTNER;
        $out = array_fill_keys(['pending','failed','processing','sent','suppressed','quarantined','browser_only'], 0);
        $out['table'] = $partner ? self::partnerTableReady() : self::tableReady();
        $out['last_worker_at'] = AppSettings::get('meta.worker_last_run', '');
        if (!$out['table']) {
            return $out;
        }
        try {
            $pdo = Database::pdo();
            // Order references distinguish older Website rows as well as newly migrated rows.
            $scope = $partner ? 'partner_creator_id IS NOT NULL' : 'order_id IS NOT NULL';
            foreach ($pdo->query("SELECT status, COUNT(*) c FROM meta_capi_events
                WHERE $scope AND (tracking_mode IS NOT NULL OR status = 'quarantined') GROUP BY status") as $row) {
                $out[$row['status']] = (int) $row['c'];
            }
            $stmt = $pdo->prepare("SELECT MAX(sent_at) FROM meta_capi_events
                WHERE $scope AND dataset_id = ? AND tracking_mode = ? AND tracking_environment = ? AND test_event_code <=> ?");
            $destination = $partner ? [MetaPartnerEvents::DATASET_ID, 'production', MetaAdsSettings::environment(), null]
                : [MetaAdsSettings::effectiveDatasetId(), MetaAdsSettings::mode(),
                MetaAdsSettings::environment(), MetaAdsSettings::testEventCode()];
            $stmt->execute($destination);
            $out['last_sent_at'] = $stmt->fetchColumn();
            $stmt->execute([$partner ? MetaPartnerEvents::DATASET_ID : MetaAdsSettings::WEBSITE_DATASET_ID,
                'production', 'production', null]);
            $out['last_production_sent_at'] = $stmt->fetchColumn();
            $stmt = $pdo->prepare("SELECT tracking_failure_at, tracking_failure_reason FROM meta_capi_events
                WHERE $scope AND dataset_id = ? AND tracking_mode = ? AND tracking_environment = ? AND test_event_code <=> ?
                  AND tracking_failure_at IS NOT NULL ORDER BY tracking_failure_at DESC LIMIT 1");
            $stmt->execute($destination);
            $last = $stmt->fetch() ?: [];
            $out['last_failure_at'] = $last['tracking_failure_at'] ?? null;
            $out['last_error'] = $last['tracking_failure_reason'] ?? null;
            $out['oldest_pending'] = $pdo->query("SELECT MIN(created_at) FROM meta_capi_events
                WHERE $scope AND (status IN ('pending','processing') OR (status = 'failed' AND next_attempt_at IS NOT NULL))")->fetchColumn();
            if (!$partner) {
                $out['enqueue_failures'] = (int) $pdo->query("SELECT COUNT(*) FROM admin_audit_logs
                    WHERE action = 'meta.capi.enqueue_failed'")->fetchColumn();
            }
        } catch (Throwable $e) {
            $out['unavailable'] = true;
        }

        return $out;
    }
}
