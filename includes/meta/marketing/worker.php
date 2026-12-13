<?php

declare(strict_types=1);

/** Each committed page advances the checkpoint. Insight slices publish only after their final page. */
final class MetaMarketingWorker
{
    private const HISTORY_DAYS_PER_CYCLE = 4;
    private const MAX_PAGES = 500;
    private const MAX_RETRIES = 5;

    public static function run(?Closure $transport = null, int $maxRequests = 12): array
    {
        if (PHP_SAPI !== 'cli' || !MetaMarketingSettings::ready()) {
            throw new RuntimeException('The Marketing API worker requires CLI and the Phase 3 migration.');
        }
        return MetaMarketingSettings::locked(
            static fn (PDO $pdo): array => self::work($pdo, $transport, max(1, min(12, $maxRequests))),
            static fn (): array => ['status' => 'busy', 'requests' => 0]
        );
    }

    private static function work(PDO $pdo, ?Closure $transport, int $maximum): array
    {
        $config = MetaMarketingSettings::config();
        $id = $config['account_id'];
        if ($id === null) {
            return ['status' => 'unconfigured', 'requests' => 0];
        }
        $stmt = $pdo->prepare('SELECT * FROM meta_marketing_sync_state WHERE account_id = ? AND revision = ?');
        $stmt->execute([$id, $config['revision']]);
        $state = $stmt->fetch();
        if (!$state) {
            return ['status' => 'unconfigured', 'requests' => 0];
        }
        $deadline = hrtime(true) + 25_000_000_000;
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 2');
        self::cleanStaging($pdo);

        if (self::future($state['retry_at'])) {
            return ['status' => 'waiting', 'requests' => 0];
        }
        $job = json_decode((string) ($state['checkpoint'] ?? ''), true);
        if (!is_array($job)) {
            $kind = $state['requested'] ?? null;
            if ($kind === null && $config['enabled'] && !self::future($state['due_at'])) {
                $kind = 'sync';
            }
            if ($kind === null || ($kind === 'sync' && !$config['enabled'])) {
                return ['status' => 'idle', 'requests' => 0];
            }
            $job = ['kind' => $kind, 'phase' => 'account', 'portfolio' => $config['portfolio_id'] !== null,
                'edge_index' => 0, 'day_index' => 0, 'slice_index' => 0,
                'accounts_verified' => 0, 'entity_rows' => 0, 'insight_rows' => 0, 'published_slices' => 0, 'issues' => []];
            self::newPageSet($job);
            $pdo->prepare("UPDATE meta_marketing_sync_state SET requested = NULL, checkpoint = ?, status = 'running'
                WHERE account_id = ? AND revision = ?")->execute([self::json($job), $id, $config['revision']]);
        }

        $token = MetaMarketingSettings::readToken();
        if ($token === null || MetaMarketingSettings::expired($config)) {
            $reason = $token === null ? 'missing_token' : 'expired';
            self::failJob($pdo, $config, $job, $reason);
            return ['status' => 'failed', 'reason' => $reason, 'requests' => 0];
        }
        $client = new MetaMarketingClient($config['version'], $token, $transport);
        $attempts = (int) $state['retry_count'];
        $requests = 0;
        while ($requests < $maximum && hrtime(true) + 6_000_000_000 < $deadline) {
            $requests++;
            try {
                $reply = self::request($client, $config, $job);
                Database::transaction(static function (PDO $pdo) use ($config, &$job, $client, $reply): void {
                    self::apply($pdo, $config, $job, $client, $reply);
                    if ($job['phase'] === 'done') {
                        self::complete($pdo, $config, $job);
                    } else {
                        self::persist($pdo, $config, $job, $client, 0, $client->pauseSeconds, null);
                    }
                });
            } catch (MetaMarketingFailure $error) {
                if ($error->retryable && $attempts + 1 < self::MAX_RETRIES) {
                    $attempts++;
                    $delay = max($error->retryAfter, min(3600, 60 * (2 ** ($attempts - 1))));
                    self::persist($pdo, $config, $job, $client, $attempts, $delay, $error->reason);
                    self::connectionFailure($pdo, $config, $error->reason);
                    return ['status' => 'retry', 'reason' => $error->reason, 'requests' => $requests];
                }

                $handled = Database::transaction(static function (PDO $pdo) use ($error, $config, &$job, $client): bool {
                    if (!self::recoverOrSkip($pdo, $config, $job, $error)) {
                        self::failJob($pdo, $config, $job, $error->reason, $error->retryAfter);
                        return false;
                    }
                    if ($job['phase'] === 'done') {
                        self::complete($pdo, $config, $job);
                    } else {
                        self::persist($pdo, $config, $job, $client, 0, max($error->retryAfter, $client->pauseSeconds), $error->reason);
                    }
                    return true;
                });
                if (!$handled) {
                    return ['status' => 'failed', 'reason' => $error->reason, 'requests' => $requests];
                }
            } catch (Throwable $e) {
                // The durable checkpoint is still on the page that failed to commit.
                $checkpoint = $pdo->prepare('SELECT checkpoint FROM meta_marketing_sync_state WHERE account_id = ?');
                $checkpoint->execute([$id]);
                $saved = json_decode((string) $checkpoint->fetchColumn(), true);
                if (is_array($saved) && $attempts + 1 < self::MAX_RETRIES) {
                    self::persist($pdo, $config, $saved, $client, $attempts + 1, 120, 'storage');
                } else {
                    self::failJob($pdo, $config, $job, 'storage');
                }
                return ['status' => 'failed', 'reason' => 'storage', 'requests' => $requests];
            }
            if ($job['phase'] === 'done') {
                return ['status' => $job['issues'] === [] ? 'complete' : 'partial', 'kind' => $job['kind'], 'requests' => $requests];
            }
            if ($client->pauseSeconds > 0) {
                return ['status' => 'waiting', 'reason' => 'rate_limited', 'requests' => $requests];
            }
            $attempts = 0;
        }
        return ['status' => 'running', 'requests' => $requests];
    }

    private static function future(?string $value): bool
    {
        return $value !== null && strtotime($value . ' UTC') > time();
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function request(MetaMarketingClient $client, array $config, array $job): array
    {
        $id = $config['account_id'];
        switch ($job['phase']) {
            case 'account':
                return $client->account($id, $job['portfolio']);
            case 'permissions':
                return $client->permissions();
            case 'probe':
                return $client->insights($id, [
                    'fields' => 'account_id,account_currency,date_start,date_stop,impressions',
                    'level' => 'account', 'time_increment' => 1, 'limit' => 1,
                    'time_range' => self::json(['since' => $job['closed_date'], 'until' => $job['closed_date']]),
                ]);
            case 'entities':
                [$level, $archived] = self::entityStage($job);
                $query = MetaMarketingData::entityQuery($level, $archived, $job['reduced']);
                return $client->entities($id, MetaMarketingData::EDGES[$level], self::withCursor($query, $job));
            case 'insights':
                [$day, $level, $dataset] = self::insightStage($job);
                $query = MetaMarketingData::insightQuery($day, $level, $dataset, $config, $job['reduced']);
                return $client->insights($id, self::withCursor($query, $job));
            default:
                throw new LogicException('Invalid Marketing API checkpoint.');
        }
    }

    private static function withCursor(array $query, array $job): array
    {
        if ($job['cursor'] !== null) {
            $query['after'] = $job['cursor'];
        }
        return $query;
    }

    private static function entityStage(array $job): array
    {
        $levels = array_keys(MetaMarketingData::EDGES);
        return [$levels[intdiv($job['edge_index'], 2)], $job['edge_index'] % 2 === 1];
    }

    private static function insightStage(array $job): array
    {
        [$level, $dataset] = MetaMarketingData::slices()[$job['slice_index']];
        return [$job['days'][$job['day_index']], $level, $dataset];
    }

    private static function apply(PDO $pdo, array $config, array &$job, MetaMarketingClient $client, array $reply): void
    {
        $id = $config['account_id'];
        if ($job['phase'] === 'account') {
            $account = MetaMarketingData::account($reply, $config);
            $job['series'] = MetaMarketingData::series($config, $account);
            $job['closed_date'] = (new DateTimeImmutable('yesterday', new DateTimeZone($account['timezone_name'])))->format('Y-m-d');
            $pdo->prepare("UPDATE meta_marketing_accounts SET name=?, currency=?, timezone_name=?, portfolio_id=?, account_status=?,
                checked_revision=?, connection_status='connected', permission_status='unknown', last_connected_at=UTC_TIMESTAMP()
                WHERE account_id=?")->execute([$account['name'], $account['currency'], $account['timezone_name'], $account['portfolio_id'],
                    $account['account_status'], $config['revision'], $id]);
            if ($config['portfolio_id'] !== null && $account['portfolio_id'] === null) {
                self::issue($job, 'portfolio', 'unsupported');
            }
            $job['phase'] = 'permissions';
            return;
        }
        if ($job['phase'] === 'permissions') {
            $page = $client->page($reply, null);
            $grants = [];
            foreach ($page['rows'] as $permission) {
                if (is_array($permission) && ($permission['status'] ?? '') === 'granted' && is_string($permission['permission'] ?? null)) {
                    $grants[] = $permission['permission'];
                }
            }
            foreach ($grants as $name) {
                if (in_array($name, ['ads_management', 'business_management', 'catalog_management'], true)
                    || str_starts_with($name, 'pages_manage_')) {
                    throw new MetaMarketingFailure('excessive_permissions');
                }
            }
            if (!in_array('ads_read', $grants, true) && $page['cursor'] === null) {
                throw new MetaMarketingFailure('missing_ads_read');
            }
            $permissionStatus = $page['cursor'] !== null ? 'unavailable' : 'ads_read';
            $pdo->prepare('UPDATE meta_marketing_accounts SET permission_status = ? WHERE account_id = ?')
                ->execute([$permissionStatus, $id]);
            if ($permissionStatus === 'unavailable') {
                self::issue($job, 'permissions', 'unsupported');
            }
            $job['phase'] = 'probe';
            return;
        }
        if ($job['phase'] === 'probe') {
            // A zero-row result still establishes report access for the exact account.
            $page = $client->page($reply, null);
            foreach ($page['rows'] as $row) {
                MetaMarketingData::insight(self::row($row), $id, $job['series'], $job['closed_date'], 'account', 'base');
            }
            $pdo->prepare("UPDATE meta_marketing_accounts SET connection_status='verified', last_verified_at=UTC_TIMESTAMP()
                WHERE account_id=? AND checked_revision=?")->execute([$id, $config['revision']]);
            $job['accounts_verified'] = 1;
            $job['phase'] = $job['kind'] === 'verify' ? 'done' : 'entities';
            return;
        }
        $page = $client->page($reply, $job['cursor']);
        self::rememberCursor($job, $page['cursor']);
        if ($job['phase'] === 'entities') {
            [$level] = self::entityStage($job);
            $rows = array_map(static fn ($row): array => MetaMarketingData::entity(self::row($row), $level, $id), $page['rows']);
            self::saveEntities($pdo, $id, $level, $rows);
            $job['entity_rows'] += count($rows);
            if ($page['cursor'] === null) {
                self::advanceEntity($pdo, $config, $job);
            }
            return;
        }

        [$day, $level, $dataset] = self::insightStage($job);
        $rows = array_map(static fn ($row): array => MetaMarketingData::insight(
            self::row($row), $id, $job['series'], $day, $level, $dataset
        ), $page['rows']);
        self::touchSlice($pdo, $id, $job, 'pending', null);
        self::saveInsights($pdo, $id, $job, $rows);
        $job['insight_rows'] += count($rows);
        if ($page['cursor'] === null) {
            self::publish($pdo, $id, $job);
            self::advanceInsight($job);
        }
    }

    private static function row($row): array
    {
        if (!is_array($row)) {
            throw new MetaMarketingFailure('invalid_response');
        }
        return $row;
    }

    private static function newPageSet(array &$job): void
    {
        $job['cursor'] = null;
        $job['cursor_keys'] = [];
        $job['page_count'] = 0;
        $job['generation'] = bin2hex(random_bytes(16));
        $job['restarted'] = false;
        $job['reduced'] = false;
    }

    private static function rememberCursor(array &$job, ?string $cursor): void
    {
        if ($cursor !== null) {
            $key = substr(hash('sha256', $cursor), 0, 24);
            if ($job['page_count'] >= self::MAX_PAGES || in_array($key, $job['cursor_keys'], true)) {
                throw new MetaMarketingFailure('pagination');
            }
            $job['cursor_keys'][] = $key;
        }
        $job['page_count']++;
        $job['cursor'] = $cursor;
    }

    private static function advanceEntity(PDO $pdo, array $config, array &$job): void
    {
        $job['edge_index']++;
        self::newPageSet($job);
        if ($job['edge_index'] === count(MetaMarketingData::EDGES) * 2) {
            $job['days'] = self::planDays($pdo, $config, $job);
            $job['phase'] = 'insights';
        }
    }

    private static function planDays(PDO $pdo, array $config, array $job): array
    {
        $closed = new DateTimeImmutable($job['closed_date'], new DateTimeZone('UTC'));
        $oldest = $closed->modify('-' . ($config['history_days'] - 1) . ' days')->format('Y-m-d');
        $stmt = $pdo->prepare("SELECT report_date, COUNT(*) n FROM meta_marketing_slices
            WHERE account_id=? AND series_key=? AND report_date BETWEEN ? AND ?
              AND (active_generation IS NOT NULL OR status='unsupported') GROUP BY report_date");
        $stmt->execute([$config['account_id'], $job['series']['series_key'], $oldest, $job['closed_date']]);
        $done = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $expected = count(MetaMarketingData::slices());
        $days = [];
        $backfill = 0;
        for ($i = 0; $i < $config['history_days']; $i++) {
            $day = $closed->modify("-$i days")->format('Y-m-d');
            if ($i < $config['refresh_days']) {
                $days[] = $day;
            } elseif ($backfill < self::HISTORY_DAYS_PER_CYCLE && (int) ($done[$day] ?? 0) < $expected) {
                $days[] = $day;
                $backfill++;
            }
        }
        return $days;
    }

    private static function advanceInsight(array &$job): void
    {
        $job['slice_index']++;
        if ($job['slice_index'] === count(MetaMarketingData::slices())) {
            $job['slice_index'] = 0;
            $job['day_index']++;
        }
        if ($job['day_index'] >= count($job['days'])) {
            $job['phase'] = 'done';
        }
        self::newPageSet($job);
    }

    private static function issue(array &$job, string $task, string $code): void
    {
        $key = $task . ':' . $code;
        if (count($job['issues']) < 80 && !isset($job['issues'][$key])) {
            $job['issues'][$key] = ['task' => $task, 'code' => $code];
        }
    }

    private static function recoverOrSkip(PDO $pdo, array $config, array &$job, MetaMarketingFailure $error): bool
    {
        $phase = $job['phase'];
        $id = $config['account_id'];
        $reason = $error->reason;
        if ($phase === 'account' && $reason === 'unsupported' && $job['portfolio']) {
            $job['portfolio'] = false;
            return true;
        }
        if ($phase === 'permissions' && in_array($reason, ['unsupported', 'permission_denied', 'pagination'], true)) {
            $pdo->prepare("UPDATE meta_marketing_accounts SET permission_status='unavailable' WHERE account_id=?")->execute([$id]);
            self::issue($job, 'permissions', 'unsupported');
            $job['phase'] = 'probe';
            return true;
        }
        if (!in_array($phase, ['entities', 'insights'], true)
            || in_array($reason, ['invalid_token', 'expired', 'missing_ads_read', 'account_mismatch', 'metadata_mismatch', 'version_mismatch', 'disabled'], true)) {
            return false;
        }
        if ($job['page_count'] > 0 && in_array($reason, ['unsupported', 'pagination'], true) && !$job['restarted']) {
            $reduced = $job['reduced'];
            self::newPageSet($job);
            $job['restarted'] = true;
            $job['reduced'] = $reduced;
            return true;
        }
        if ($phase === 'entities') {
            [$level, $archived] = self::entityStage($job);
            if ($reason === 'unsupported' && !$job['reduced']) {
                self::issue($job, $level . ($archived ? '_archived' : ''), 'limited_fields');
                self::newPageSet($job);
                $job['reduced'] = true;
                return true;
            }
            if ($reason === 'permission_denied' && !$archived) {
                return false;
            }
            self::issue($job, $level . ($archived ? '_archived' : ''), $reason);
            self::advanceEntity($pdo, $config, $job);
            return true;
        }

        [, $level, $dataset] = self::insightStage($job);
        if ($dataset === 'base' && $reason === 'unsupported' && !$job['reduced']) {
            self::issue($job, $level . '_base', 'limited_fields');
            self::newPageSet($job);
            $job['reduced'] = true;
            return true;
        }
        if ($dataset === 'base' && $reason === 'permission_denied') {
            return false;
        }
        $status = $reason === 'unsupported' ? 'unsupported' : 'failed';
        self::issue($job, $level . '_' . $dataset, $reason);
        self::touchSlice($pdo, $id, $job, $status, $reason);
        self::advanceInsight($job);
        return true;
    }

    private static function saveEntities(PDO $pdo, string $id, string $level, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $args = [];
        foreach ($rows as $row) {
            array_push($args, $id, $level, $row['entity_id'], $row['campaign_id'], $row['adset_id'], $row['name'],
                $row['configured_status'], $row['effective_status'], self::json($row['attributes']));
        }
        $values = implode(',', array_fill(0, count($rows), '(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())'));
        $pdo->prepare("INSERT INTO meta_marketing_entities
            (account_id,entity_level,entity_id,campaign_id,adset_id,name,configured_status,effective_status,attributes,synced_at)
            VALUES $values ON DUPLICATE KEY UPDATE campaign_id=COALESCE(VALUES(campaign_id),campaign_id),
            adset_id=COALESCE(VALUES(adset_id),adset_id), name=COALESCE(VALUES(name),name),
            configured_status=COALESCE(VALUES(configured_status),configured_status),
            effective_status=COALESCE(VALUES(effective_status),effective_status), attributes=VALUES(attributes), synced_at=VALUES(synced_at)")
            ->execute($args);
    }

    private static function sliceIdentity(string $id, array $job): array
    {
        return [$id, $job['series']['series_key'], ...self::insightStage($job)];
    }

    private const SLICE_WHERE = 'account_id=? AND series_key=? AND report_date=? AND reporting_level=? AND dataset=?';

    private static function touchSlice(PDO $pdo, string $id, array $job, string $status, ?string $error): void
    {
        $series = $job['series'];
        $pdo->prepare("INSERT INTO meta_marketing_slices
            (account_id,series_key,report_date,reporting_level,dataset,version,currency,timezone_name,attribution,status,last_error_code,attempted_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE status=VALUES(status), last_error_code=VALUES(last_error_code), attempted_at=VALUES(attempted_at)")
            ->execute([...self::sliceIdentity($id, $job), $series['version'], $series['currency'], $series['timezone_name'],
                self::json($series['attribution']), $status, $error]);
    }

    private static function saveInsights(PDO $pdo, string $id, array $job, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $args = [];
        $prefix = self::sliceIdentity($id, $job);
        foreach ($rows as $row) {
            array_push($args, ...[...$prefix, $job['generation'], $row['entity_id'], $row['dimensions_key'], $row['campaign_id'],
                $row['adset_id'], self::json($row['dimensions']), self::json($row['metrics'])]);
        }
        $values = implode(',', array_fill(0, count($rows), '(?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())'));
        $pdo->prepare("INSERT INTO meta_marketing_insights
            (account_id,series_key,report_date,reporting_level,dataset,generation,entity_id,dimensions_key,campaign_id,adset_id,dimensions,metrics,received_at)
            VALUES $values ON DUPLICATE KEY UPDATE campaign_id=VALUES(campaign_id),adset_id=VALUES(adset_id),
            metrics=VALUES(metrics),received_at=VALUES(received_at)")->execute($args);
    }

    private static function publish(PDO $pdo, string $id, array &$job): void
    {
        $generation = $job['generation'];
        $identity = self::sliceIdentity($id, $job);
        if ($job['reduced']) {
            $stmt = $pdo->prepare('SELECT published_quality FROM meta_marketing_slices WHERE ' . self::SLICE_WHERE);
            $stmt->execute($identity);
            if ($stmt->fetchColumn() === 'full') {
                $pdo->prepare("UPDATE meta_marketing_slices SET status='limited',last_error_code='limited_fields'
                    WHERE " . self::SLICE_WHERE)->execute($identity);
                $pdo->prepare('DELETE FROM meta_marketing_insights WHERE ' . self::SLICE_WHERE . ' AND generation=?')
                    ->execute([...$identity, $generation]);
                return;
            }
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM meta_marketing_insights WHERE ' . self::SLICE_WHERE . ' AND generation=?');
        $stmt->execute([...$identity, $generation]);
        $count = (int) $stmt->fetchColumn();
        $pdo->prepare('UPDATE meta_marketing_slices SET active_generation=?, row_count=?, status=?, published_quality=?,
            last_error_code=?, synced_at=UTC_TIMESTAMP() WHERE ' . self::SLICE_WHERE)
            ->execute([$generation, $count, $job['reduced'] ? 'limited' : 'ready', $job['reduced'] ? 'limited' : 'full',
                $job['reduced'] ? 'limited_fields' : null, ...$identity]);
        $pdo->prepare('DELETE FROM meta_marketing_insights WHERE ' . self::SLICE_WHERE . ' AND generation<>?')
            ->execute([...$identity, $generation]);
        $job['published_slices']++;
        [$day, $level] = self::insightStage($job);
        if ($level === 'account') {
            $job['last_date'] = max($job['last_date'] ?? $day, $day);
        }
    }

    private static function persist(PDO $pdo, array $config, array $job, MetaMarketingClient $client, int $attempts, int $delay, ?string $reason): void
    {
        $pdo->prepare("UPDATE meta_marketing_sync_state SET checkpoint=?, status=?, retry_count=?, retry_at=?, rate_percent=?,
                last_error_code=COALESCE(?, last_error_code), last_failed_at=IF(? IS NULL,last_failed_at,UTC_TIMESTAMP())
            WHERE account_id=? AND revision=?")->execute([self::json($job), $delay > 0 ? 'retry' : 'running', $attempts,
                $delay > 0 ? gmdate('Y-m-d H:i:s', time() + $delay) : null, $client->ratePercent ?: null,
                $reason, $reason, $config['account_id'], $config['revision']]);
        if ($reason === null && $job['accounts_verified'] === 1) {
            $pdo->prepare("UPDATE meta_marketing_accounts SET connection_status='verified'
                WHERE account_id=? AND checked_revision=? AND connection_status='temporarily_unavailable'")
                ->execute([$config['account_id'], $config['revision']]);
        }
    }

    private static function complete(PDO $pdo, array $config, array $job): void
    {
        $sync = $job['kind'] === 'sync';
        $complete = $job['issues'] === [];
        $result = ['kind' => $job['kind'], 'entity_rows' => $job['entity_rows'], 'insight_rows' => $job['insight_rows'],
            'published_slices' => $job['published_slices'], 'issues' => array_values($job['issues'])];
        $date = $job['last_date'] ?? null;
        $series = $date === null ? null : $job['series']['series_key'];
        $resultField = $sync ? 'result' : 'verification_result';
        $pdo->prepare("UPDATE meta_marketing_sync_state SET checkpoint=NULL,
            status=IF(requested IS NULL, ?, 'queued'), due_at=IF(?,UTC_TIMESTAMP()+INTERVAL ? MINUTE,due_at),
            last_completed_at=IF(?,UTC_TIMESTAMP(),last_completed_at),
            last_success_at=IF(?,UTC_TIMESTAMP(),last_success_at), last_partial_at=IF(?,UTC_TIMESTAMP(),last_partial_at),
            last_synced_date=CASE WHEN ? IS NULL THEN last_synced_date WHEN last_synced_series_key=? THEN
                GREATEST(COALESCE(last_synced_date,?),?) ELSE ? END,
            last_synced_series_key=COALESCE(?,last_synced_series_key),
            retry_count=0,retry_at=NULL,$resultField=? WHERE account_id=? AND revision=?")
            ->execute([$complete ? 'complete' : 'partial', (int) $sync, $config['frequency_minutes'], (int) $sync,
                (int) ($sync && $complete), (int) ($sync && !$complete), $date, $series, $date, $date, $date, $series,
                self::json($result), $config['account_id'], $config['revision']]);
    }

    private static function failJob(PDO $pdo, array $config, array $job, string $reason, int $pause = 0): void
    {
        self::connectionFailure($pdo, $config, $reason);
        $result = ['kind' => $job['kind'], 'entity_rows' => $job['entity_rows'], 'insight_rows' => $job['insight_rows'],
            'published_slices' => $job['published_slices'], 'issues' => [['task' => $job['phase'], 'code' => $reason],
                ...array_values($job['issues'])]];
        $resultField = $job['kind'] === 'sync' ? 'result' : 'verification_result';
        $pdo->prepare("UPDATE meta_marketing_sync_state SET status='failed', checkpoint=NULL,
                last_error_code=?,last_failed_at=UTC_TIMESTAMP(), retry_at=?,retry_count=0,
                due_at=?, $resultField=?
            WHERE account_id=? AND revision=?")->execute([$reason, $pause > 0 ? gmdate('Y-m-d H:i:s', time() + $pause) : null,
                gmdate('Y-m-d H:i:s', time() + max($pause, $config['frequency_minutes'] * 60)), self::json($result),
                $config['account_id'], $config['revision']]);
    }

    private static function connectionFailure(PDO $pdo, array $config, string $reason): void
    {
        $status = match ($reason) {
            'expired', 'invalid_token', 'permission_denied', 'excessive_permissions', 'account_mismatch', 'version_mismatch' => $reason,
            'missing_ads_read' => 'permission_denied',
            'network', 'unavailable', 'rate_limited' => 'temporarily_unavailable',
            default => null,
        };
        if ($status !== null) {
            $pdo->prepare('UPDATE meta_marketing_accounts SET connection_status=?,checked_revision=?,last_failed_at=UTC_TIMESTAMP(),
                last_error_code=? WHERE account_id=?')->execute([$status, $config['revision'], $reason, $config['account_id']]);
        }
    }

    /** Only discarded, unpublished staging generations are eligible for cleanup. */
    private static function cleanStaging(PDO $pdo): void
    {
        $pdo->exec("DELETE FROM meta_marketing_insights AS i WHERE i.received_at < UTC_TIMESTAMP()-INTERVAL 14 DAY
            AND NOT EXISTS (SELECT 1 FROM meta_marketing_slices s WHERE s.account_id=i.account_id AND s.series_key=i.series_key
                AND s.report_date=i.report_date AND s.reporting_level=i.reporting_level AND s.dataset=i.dataset
                AND s.active_generation=i.generation)
            AND NOT EXISTS (SELECT 1 FROM meta_marketing_sync_state r WHERE r.account_id=i.account_id AND
                JSON_UNQUOTE(JSON_EXTRACT(r.checkpoint,'$.generation'))=i.generation)
            LIMIT 250");
    }
}
