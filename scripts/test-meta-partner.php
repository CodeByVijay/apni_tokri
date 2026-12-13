<?php

declare(strict_types=1);

// Run through scripts/run-in-disposable-db.php with the Partner Hub checkout beside this one.
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once __DIR__ . '/lib/test_script_safety.php';
require_once __DIR__ . '/includes/disposable_db_runner.php';
require_once APNI_TOKRI_ROOT . '/includes/admin/partner_admin.php';

TestScriptSafety::assertDisposableDatabaseOrAbort();

function partnerCheck(bool $passed, string $label): void
{
    if (!$passed) {
        throw new RuntimeException('FAIL ' . $label);
    }
    echo "PASS {$label}\n";
}

$pdo = Database::pdo();
$partnerRoot = dirname(APNI_TOKRI_ROOT) . '/veggie_tokri_partner_hub';
$paths = glob($partnerRoot . '/database/00*.sql') ?: [];
partnerCheck(count($paths) === 6, 'Partner Hub migration fixtures located');
foreach (['1.66.0_partner_hub_admin_mvp', '1.67.0_partner_hub_step_b_coupons_referrals',
    '1.70.0_partner_hub_application_refs_and_resend', '1.71.0_partner_hub_reconsideration_and_contact_verification',
    '1.81.0_partner_meta_tracking'] as $migration) {
    $paths[] = APNI_TOKRI_ROOT . '/database/migrations/' . $migration . '.sql';
}
foreach ($paths as $path) {
    if (str_contains($path, '/1.70.0_') || str_contains($path, '/1.71.0_')) {
        // These migrations place multiple prepared statements on the same line.
        $database = AppEnvironment::databaseName();
        $ok = disposable_mysql_exec(AppEnvironment::databaseConfig(),
            escapeshellarg($database) . ' < ' . escapeshellarg($path), $database) === 0;
    } else {
        $ok = disposable_apply_migration_file($pdo, AppEnvironment::databaseName(), $path)['ok'];
    }
    if (!$ok) {
        throw new RuntimeException(basename($path) . ': migration failed');
    }
}

define('PH_APP_ENTRY', true);
require_once $partnerRoot . '/includes/creator_account.php';
$_SERVER['HTTP_HOST'] = 'partner.veggietokri.com';
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_USER_AGENT'] = 'PartnerTrackingFixture/1.0';
$_SERVER['REQUEST_METHOD'] = 'GET';

$key = tempnam(sys_get_temp_dir(), 'vt-meta-partner-');
file_put_contents($key, random_bytes(32));
chmod($key, 0600);
$invoices = $key . '-invoices';
mkdir($invoices, 0700);
register_shutdown_function(static function () use ($key, $invoices): void {
    unlink($key);
    rmdir($invoices);
});
$config = App::config();
$config['encryption']['master_key_path'] = $key;
$config['storage']['invoices_path'] = $invoices;
$config['app']['env'] = 'production';
$config['database']['role'] = 'production';
$config['meta_tracking'] = ['production_dataset_id' => MetaAdsSettings::WEBSITE_DATASET_ID, 'test_dataset_id' => '987654321'];
App::setConfig($config);

$settings = static fn(string $dataset, string $token): array => [
    'tracking_mode' => 'production', 'pixel_enabled' => '1', 'pixel_id' => $dataset,
    'capi_enabled' => '1', 'dataset_id' => $dataset, 'capi_access_token' => $token,
];
$websiteToken = 'synthetic-website-token-001';
$partnerToken = 'synthetic-partner-token-002';
partnerCheck(MetaCapi::partnerTableReady(), 'outbox and consent schema are ready');
partnerCheck(MetaAdsSettings::partnerFormState()['dataset_id'] === MetaPartnerEvents::DATASET_ID
    && MetaAdsSettings::partnerFormState()['tracking_mode'] === 'disabled', 'Partner Hub has its own fixed dataset and starts disabled');
partnerCheck(MetaAdsSettings::saveChannel('website', $settings(MetaAdsSettings::WEBSITE_DATASET_ID, $websiteToken))['ok']
    && MetaAdsSettings::saveChannel('partner', $settings(MetaPartnerEvents::DATASET_ID, $partnerToken))['ok'], 'both channels save independently');
partnerCheck(!MetaAdsSettings::saveChannel('website', $settings(MetaPartnerEvents::DATASET_ID, $websiteToken))['ok']
    && !MetaAdsSettings::saveChannel('partner', $settings(MetaAdsSettings::WEBSITE_DATASET_ID, $partnerToken))['ok'], 'admin rejects swapped IDs');
partnerCheck(!MetaAdsSettings::destinationAllowed('production', MetaPartnerEvents::DATASET_ID, null), 'Website worker rejects the Partner dataset');
$stored = $pdo->query("SELECT setting_value, is_encrypted FROM settings WHERE setting_key = 'meta.partner.capi_access_token'")->fetch();
partnerCheck((int) $stored['is_encrypted'] === 1 && $stored['setting_value'] !== $partnerToken
    && !array_key_exists('capi_access_token', MetaAdsSettings::partnerFormState()), 'Partner token is encrypted and absent from form data');
$metaForm = MetaAdsSettings::adminFormState();
$metaStatus = MetaAdsSettings::statusSummary();
$metaErrors = $metaPosted = [];
$metaErrorChannel = '';
$useDb = true;
ob_start();
require APNI_TOKRI_ROOT . '/admin/meta/pages/pixel-capi.php';
$settingsHtml = ob_get_clean();
partnerCheck(str_contains($settingsHtml, 'Website – Customer Acquisition') && str_contains($settingsHtml, 'Partner Hub – Recruitment')
    && str_contains($settingsHtml, 'value="1681995776719108"') && str_contains($settingsHtml, 'value="1881998369507184"')
    && !str_contains($settingsHtml, $websiteToken) && !str_contains($settingsHtml, $partnerToken)
    && substr_count($settingsHtml, 'name="_csrf_token"') === 6, 'both forms render their own IDs and CSRF tokens without exposing credentials');

$requests = [];
$retryEvent = null;
PaymentHttp::$testHandler = static function ($method, $url, $body, $headers) use (&$requests, &$retryEvent): array {
    $requests[] = [$url, $body, $headers];
    if ($retryEvent !== null && $body['data'][0]['event_id'] === $retryEvent) {
        $retryEvent = null;
        return ['status' => 503, 'json' => ['error' => ['message' => 'Untrusted upstream detail']]];
    }
    return ['status' => 200, 'json' => ['events_received' => 1]];
};
foreach (['website' => [MetaAdsSettings::WEBSITE_DATASET_ID, $websiteToken], 'partner' => [MetaPartnerEvents::DATASET_ID, $partnerToken]] as $channel => [$id, $token]) {
    $result = MetaAdsSettings::testConnection($channel, ['connection_test_code' => 'TEST1000']);
    [$url, $body, $headers] = end($requests);
    partnerCheck($result['ok'] && str_ends_with($url, '/' . $id . '/events')
        && $headers === ['Authorization: Bearer ' . $token] && $body['test_event_code'] === 'TEST1000'
        && $body['data'][0]['event_name'] === 'VeggieTokriConnectionTest', $channel . ' test code and token stay on its dataset');
}
partnerCheck(MetaCapi::stats('partner')['sent'] === 0 && MetaCapi::stats('website')['sent'] === 0, 'synthetic tests stay out of conversion statistics');

$profile = ['full_name' => 'Fixture Partner', 'category' => 'content_creators', 'city' => 'Indore', 'social_details' => '', 'content_language' => 'en'];
$create = static function (int $n) use ($pdo, $profile): ?array {
    return ph_register_creator($pdo, $profile, 'fixture' . $n . '@example.test', '+91910000000' . $n, 'FixturePassword123!', true);
};
$events = static function (?array $creator = null) use ($pdo): array {
    $sql = 'SELECT * FROM meta_capi_events WHERE partner_creator_id IS NOT NULL';
    $stmt = $pdo->prepare($creator ? $sql . ' AND partner_creator_id = ? ORDER BY id' : $sql . ' ORDER BY id');
    $stmt->execute($creator ? [$creator['id']] : []);
    return $stmt->fetchAll();
};
$names = static fn(?array $creator = null): array => array_column($events($creator), 'event_name');
$setConsent = static function (bool $marketing, bool $expired = false): array {
    $state = ['v' => 1, 'analytics' => true, 'marketing' => $marketing, 'grant' => $marketing ? bin2hex(random_bytes(16)) : null,
        'expires' => time() + ($expired ? -1 : MetaPartnerEvents::CONSENT_TTL - 30)];
    $_COOKIE['__Host-ph_consent'] = rtrim(strtr(base64_encode(json_encode($state)), '+/', '-_'), '=');
    return $state;
};
$setConsent(false);
$noConsent = $create(1);
partnerCheck($noConsent && !$noConsent['meta_registration_event'] && !$names($noConsent), 'analytics and marketing-email opt-in do not grant advertising consent');
$setConsent(true, true);
$expired = $create(2);
partnerCheck($expired && !$names($expired), 'expired marketing cookie blocks conversion');
$consent = $setConsent(true);
$pending = $create(3);
partnerCheck($pending['status'] === 'pending' && $names($pending) === ['CompleteRegistration'], 'successful pending registration queues one conversion');
partnerCheck($create(3) === null && $names($pending) === ['CompleteRegistration'], 'failed duplicate registration queues no conversion');
$row = $events($pending)[0];
$payload = json_decode($row['payload_json'], true);
partnerCheck($row['event_id'] === $pending['meta_registration_event'] && $payload['event_source_url'] === MetaPartnerEvents::REGISTER_SOURCE
    && abs(time() - $payload['event_time']) < 10 && $payload['user_data']['em'] === [hash('sha256', 'fixture3@example.test')]
    && $payload['user_data']['ph'] === [hash('sha256', '919100000003')], 'browser and server share an ID, source URL, event time and hashed matching data');

$_SESSION['ph_meta_registration'] = ['creator' => (string) $pending['id'], 'until' => time() + 60, 'event_id' => $row['event_id']];
partnerCheck(ph_meta_browser_event(false, $pending, $consent, $pdo)['registration'] === $row['event_id']
    && ph_meta_browser_event(false, $pending, $consent, $pdo) === null, 'the registration landing emits CompleteRegistration once');
partnerCheck(ph_meta_browser_event(true, null, $consent, $pdo) === ['view' => true, 'registration' => null]
    && ph_meta_browser_event(true, null, null, $pdo) === null, 'recruitment PageView requires marketing consent');
$_SERVER['REQUEST_METHOD'] = 'POST';
partnerCheck(ph_meta_browser_event(true, null, $consent, $pdo) === null, 'validation errors on POST do not emit browser events');
$_SERVER['REQUEST_METHOD'] = 'GET';

$result = PartnerAdminService::transitionStatus((int) $pending['id'], 'active', 'Fixture first approval');
partnerCheck($result['ok'] && $names($pending) === ['CompleteRegistration', 'PartnerApproved', 'PartnerActivated'], 'first admin approval emits the committed approval and activation');
$id = (int) $pending['id'];
partnerCheck(!PartnerAdminService::transitionStatus($id, 'active', 'Duplicate approval request')['ok']
    && PartnerAdminService::transitionStatus($id, 'suspended', 'Fixture suspension')['ok']
    && PartnerAdminService::transitionStatus($id, 'active', 'Fixture restoration')['ok']
    && count($names($pending)) === 3, 'duplicate approval and access restoration leave conversion count unchanged');

$setConsent(true);
$reconsidered = $create(4);
$pdo->prepare("UPDATE partner_creators SET status = 'rejected' WHERE id = ?")->execute([$reconsidered['id']]);
$pdo->prepare('INSERT INTO partner_reconsideration_requests (creator_id, clarification_message) VALUES (?, ?)')->execute([$reconsidered['id'], 'Fixture review']);
$review = PartnerAdminService::reviewReconsideration((int) $pdo->lastInsertId(), 'approved', 'Fixture approval');
partnerCheck($review['ok'] && count($names($reconsidered)) === 3, 'successful reconsideration emits approval and activation');

$pdo->exec("UPDATE partner_settings SET setting_value = 'active' WHERE setting_key = 'registration_status'");
$setConsent(true);
$auto = $create(5);
partnerCheck($auto['status'] === 'active' && $names($auto) === ['CompleteRegistration', 'PartnerApproved', 'PartnerActivated'], 'configured active registration records the real automatic activation');
$withdrawnConsent = $setConsent(true);
$withdrawn = $create(6);
MetaPartnerEvents::revokeGrant($pdo, null, $withdrawnConsent['grant']);
partnerCheck(!MetaPartnerEvents::grantIsCurrent($pdo, (int) $withdrawn['id'], $withdrawnConsent['grant']), 'same-browser withdrawal works without an authenticated creator');
$setConsent(true);
$swapped = $create(7);
$pdo->prepare('UPDATE meta_capi_events SET dataset_id = ? WHERE partner_creator_id = ?')
    ->execute([MetaAdsSettings::WEBSITE_DATASET_ID, $swapped['id']]);

$requests = [];
$retryEvent = $row['event_id'];
$run = MetaCapi::processDue(20);
partnerCheck($run['sent'] === 8 && $run['failed'] === 1 && $run['suppressed'] === 3 && $run['quarantined'] === 3,
    'worker sends valid events, retries a transient error and blocks withdrawal and swapped dataset rows');
foreach ($requests as [$url, $body, $headers]) {
    if (!str_ends_with($url, '/' . MetaPartnerEvents::DATASET_ID . '/events')
        || $headers !== ['Authorization: Bearer ' . $partnerToken] || isset($body['test_event_code'])) {
        throw new RuntimeException('Partner production request used the wrong destination, token or test code.');
    }
}
partnerCheck(count($requests) === 9 && end($requests)[1]['data'][0]['action_source'] === 'system_generated', 'live Partner delivery uses only the Partner token and system status events');
$pdo->prepare('UPDATE meta_capi_events SET next_attempt_at = NOW() WHERE event_id = ?')->execute([$row['event_id']]);
partnerCheck(MetaCapi::processDue()['sent'] === 1 && end($requests)[1]['data'][0]['event_id'] === $row['event_id']
    && MetaCapi::processDue()['sent'] === 0, 'retry preserves the event ID and accepted events are not resent');
partnerCheck(MetaCapi::stats('partner')['sent'] === 9 && MetaCapi::stats('website')['sent'] === 0, 'last accepted events and counts are channel-scoped');
partnerCheck(MetaAdsSettings::saveChannel('partner', array_replace($settings(MetaPartnerEvents::DATASET_ID, ''), [
    'tracking_mode' => 'test', 'test_event_code' => 'TEST2000',
]))['ok'], 'Partner Hub test mode can be saved using its existing encrypted token');
$consent = $setConsent(true);
$inTestMode = $create(8);
partnerCheck($inTestMode && !$inTestMode['meta_registration_event'] && !$names($inTestMode)
    && ph_meta_browser_event(true, null, $consent, $pdo) === null && MetaAdsSettings::pixelReady(),
    'Partner Hub test mode pauses recruitment traffic while Website tracking stays ready');
partnerCheck(MetaAdsSettings::removeChannelToken('partner', ['confirm_clear' => '1'])['ok']
    && MetaAdsSettings::credential('partner')['value'] === null && MetaAdsSettings::credential('website')['value'] === $websiteToken,
    'clearing Partner credentials leaves Website credentials intact');
