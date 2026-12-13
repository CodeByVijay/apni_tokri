<?php

declare(strict_types=1);

if (!defined('APNI_TOKRI_ROOT') && !defined('PH_APP_ENTRY')) {
    http_response_code(403);
    exit;
}

/** Shared by the storefront admin/worker and the separately deployed Partner Hub. */
final class MetaPartnerEvents
{
    public const DATASET_ID = '1881998369507184';
    public const ORIGIN = 'https://partner.veggietokri.com';
    public const REGISTER_SOURCE = self::ORIGIN . '/register.php';
    public const CONSENT_TTL = 15552000;
    public const REGISTRATION = 'CompleteRegistration';
    private const APPROVAL = 'PartnerApproved';
    private const ACTIVATION = 'PartnerActivated';

    public static function configuration(PDO $pdo): array
    {
        return $pdo->query("SELECT setting_key, setting_value FROM partner_settings WHERE setting_key IN
            ('meta.tracking_mode','meta.pixel_enabled','meta.capi_enabled','meta.test_event_code')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public static function enabled(array $settings, string $key): bool
    {
        return ($settings['meta.tracking_mode'] ?? '') === 'production'
            && ($settings['meta.test_event_code'] ?? '') === '' && ($settings[$key] ?? '') === '1';
    }

    public static function eventId(string $event, int $creatorId): string
    {
        return 'vtph_' . hash('sha256', $event . ':' . $creatorId);
    }

    public static function grantIsCurrent(PDO $pdo, int $creatorId, string $grant, bool $lock = false): bool
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $grant)) {
            return false;
        }
        $stmt = $pdo->prepare('SELECT meta_consent_grant FROM partner_creators
            WHERE id = ? AND meta_consent_expires_at > UTC_TIMESTAMP()' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$creatorId]);
        $current = $stmt->fetchColumn();
        return is_string($current) && hash_equals($current, $grant);
    }

    public static function recordGrant(PDO $pdo, int $creatorId, string $grant, int $expires): void
    {
        $pdo->prepare('UPDATE partner_creators SET meta_consent_grant = ?, meta_consent_expires_at = ? WHERE id = ?')
            ->execute([$grant, gmdate('Y-m-d H:i:s', $expires), $creatorId]);
    }

    public static function revokeGrant(PDO $pdo, ?int $creatorId, ?string $grant): void
    {
        $pdo->prepare('UPDATE partner_creators SET meta_consent_grant = NULL, meta_consent_expires_at = NULL
            WHERE meta_consent_grant = ? OR id = ?')->execute([$grant, $creatorId]);
    }

    /** Returns a browser ID only when a consented registration may send from the browser. */
    public static function registered(PDO $pdo, int $creatorId, string $grant, int $expires, bool $autoActivated): ?string
    {
        $eventId = null;
        try {
            self::recordGrant($pdo, $creatorId, $grant, $expires);
            $settings = self::configuration($pdo);
            $browser = self::enabled($settings, 'meta.pixel_enabled');
            $eventId = $browser ? self::eventId(self::REGISTRATION, $creatorId) : null;
            if (self::enabled($settings, 'meta.capi_enabled')) {
                $names = $autoActivated ? [self::REGISTRATION, self::APPROVAL, self::ACTIVATION] : [self::REGISTRATION];
                self::enqueue($pdo, $creatorId, $names, substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 512));
            }
        } catch (Throwable $e) {
            self::handleWriteFailure($pdo, $e);
        }
        return $eventId;
    }

    /** Called in the same transaction as the first transition to Active. */
    public static function firstActivation(PDO $pdo, int $creatorId): void
    {
        try {
            if (self::enabled(self::configuration($pdo), 'meta.capi_enabled')) {
                self::enqueue($pdo, $creatorId, [self::APPROVAL, self::ACTIVATION]);
            }
        } catch (Throwable $e) {
            self::handleWriteFailure($pdo, $e);
        }
    }

    private static function enqueue(PDO $pdo, int $creatorId, array $names, string $agent = ''): void
    {
        $stmt = $pdo->prepare('SELECT email, mobile, meta_consent_grant FROM partner_creators
            WHERE id = ? AND meta_consent_grant IS NOT NULL AND meta_consent_expires_at > UTC_TIMESTAMP()');
        $stmt->execute([$creatorId]);
        $creator = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$creator) {
            return;
        }
        $userData = ['external_id' => [hash('sha256', 'veggietokri-partner:' . $creatorId)]];
        $email = strtolower(trim((string) $creator['email']));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $userData['em'] = [hash('sha256', $email)];
        }
        $phone = preg_replace('/\D/', '', (string) $creator['mobile']);
        if (preg_match('/^(?:91)?([6-9][0-9]{9})$/D', $phone, $match)) {
            $userData['ph'] = [hash('sha256', '91' . $match[1])];
        }
        $values = [];
        $placeholders = [];
        $eventTime = time();
        foreach ($names as $name) {
            $registration = $name === self::REGISTRATION;
            if ($registration && $agent === '') {
                continue;
            }
            $event = [
                'event_name' => $name,
                'event_id' => self::eventId($name, $creatorId),
                'event_time' => $eventTime,
                'action_source' => $registration ? 'website' : 'system_generated',
                'user_data' => $userData,
            ];
            if ($registration) {
                $event['event_source_url'] = self::REGISTER_SOURCE;
                $event['user_data']['client_user_agent'] = $agent;
            }
            $placeholders[] = "(?, ?, ?, ?, 'production', 'production', ?, ?)";
            array_push($values, $event['event_id'], $name, $creatorId,
                json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                self::DATASET_ID, $creator['meta_consent_grant']);
        }
        if ($values === []) {
            return;
        }
        $pdo->prepare("INSERT INTO meta_capi_events
            (event_id, event_name, partner_creator_id, payload_json, tracking_mode, tracking_environment,
             dataset_id, consent_grant_id)
            VALUES " . implode(', ', $placeholders) . ' ON DUPLICATE KEY UPDATE id = id')->execute($values);
    }

    public static function validEvent(array $row, array $event): bool
    {
        $name = $event['event_name'] ?? null;
        return $row['order_id'] === null && $row['customer_id'] === null
            && in_array($name, [self::REGISTRATION, self::APPROVAL, self::ACTIVATION], true)
            && $name === $row['event_name'] && self::eventId($name, (int) $row['partner_creator_id']) === $row['event_id']
            && ($name === self::REGISTRATION
                ? ($event['action_source'] ?? null) === 'website' && ($event['event_source_url'] ?? null) === self::REGISTER_SOURCE
                : ($event['action_source'] ?? null) === 'system_generated' && !isset($event['event_source_url']));
    }

    private static function handleWriteFailure(PDO $pdo, Throwable $e): void
    {
        error_log('Partner Meta tracking could not record the event or consent.');
        // A deadlock can roll back the whole business transaction.
        if (!$pdo->inTransaction()) {
            throw $e;
        }
    }
}
