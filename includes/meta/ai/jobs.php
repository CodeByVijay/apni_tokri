<?php

declare(strict_types=1);

final class MarketingAiJobs
{
    public static function queue(string $kind, array $input, int $owner, ?string $scheduleKey = null, ?array $investigation = null): int
    {
        MarketingAiStore::choice($kind,['analysis','verify','discover']);
        MarketingAiStore::assertAccess($owner,$kind === 'analysis' ? [] : ['settings.manage']);
        $feature = $kind === 'analysis' ? MarketingAiStore::choice($input['feature'] ?? 'ask',MarketingAiStore::FEATURES) : 'verification';
        $conversation = null;
        $payload = [];
        if ($kind === 'analysis') {
            AppSettings::resetCache();
            if (!MarketingAiStore::global()['enabled'] || !MarketingAiStore::feature($feature)['enabled']) {
                throw new DomainException('Enable the AI system and this feature first.');
            }
            $question = MarketingAiSafety::clean(MarketingAiStore::text($input['question'] ?? '',6000,true));
            if ($question === '') {
                throw new InvalidArgumentException('Provide a question for the analysis.');
            }
            $payload = ['question'=>$question,'context'=>MarketingAiTools::context($input['context'] ?? []),
                'mode'=>isset($input['mode']) ? MarketingAiStore::choice($input['mode'],MarketingAiStore::MODES) : null];
            if ($investigation !== null) {
                $payload['investigation'] = $investigation;
            }
            if (isset($input['model_id'])) {
                MarketingAiStore::assertAccess($owner,['settings.manage']);
                $payload['model_id'] = MarketingAiStore::id($input['model_id']);
            }
            if (isset($input['experts'])) {
                if (!is_array($input['experts']) || !array_is_list($input['experts']) || count($input['experts']) > 11) {
                    throw new InvalidArgumentException('Select a valid set of experts.');
                }
                $payload['experts'] = array_values(array_unique(array_map(static fn ($v)=>MarketingAiStore::choice($v,array_keys(MarketingAiStore::EXPERTS)),$input['experts'])));
            }
            if (isset($input['conversation_id'])) {
                $conversation = MarketingAiStore::id($input['conversation_id']);
                self::conversation($conversation,$owner);
            }
        } else {
            $id = MarketingAiStore::id($input[$kind === 'verify' ? 'model_id' : 'provider_id'] ?? null);
            if ($kind === 'verify' ? !MarketingAiStore::model($id) : !MarketingAiStore::provider($id)) {
                throw new InvalidArgumentException('Select an available provider or model.');
            }
            $payload['id'] = $id;
        }
        $requestId = isset($input['idempotency_key']) ? MarketingAiStore::text($input['idempotency_key'],100,true) : null;
        $payload['retain_fingerprint'] = $requestId !== null || $scheduleKey !== null;
        if ($scheduleKey !== null) {
            $payload['scheduled'] = true;
        }
        $payload['request_hash'] = hash('sha256',MarketingAiStore::json($payload));
        $fingerprint = hash('sha256',MarketingAiStore::json([$owner,$kind,$feature,$conversation,$scheduleKey,$requestId,
            $payload['retain_fingerprint'] ? null : $payload['request_hash']]));
        $lock = 'marketing-ai-queue:' . substr(hash('sha256',AppEnvironment::databaseName() . ':' . $owner),0,40);
        if ((int) MarketingAiStore::query('SELECT GET_LOCK(?,2)',[$lock])->fetchColumn() !== 1) {
            throw new DomainException('The AI queue is busy. Try again.');
        }
        try {
            $job = (int) MarketingAiStore::query('SELECT id FROM marketing_ai_jobs WHERE fingerprint=?',[$fingerprint])->fetchColumn();
            if ($job === 0) {
                $pending = (int) MarketingAiStore::query("SELECT COUNT(*) FROM marketing_ai_jobs WHERE owner_id=?
                    AND status IN ('queued','retry','running')",[$owner])->fetchColumn();
                if ($pending >= MarketingAiStore::global()['max_pending_jobs_per_admin']) {
                    throw new DomainException('This administrator has reached the active AI job limit.');
                }
                MarketingAiStore::query("INSERT INTO marketing_ai_jobs(owner_id,conversation_id,feature,kind,payload,fingerprint,available_at,created_at)
                    VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)",
                    [$owner,$conversation,$feature,$kind,MarketingAiStore::json($payload),$fingerprint]);
                $job = (int) Database::pdo()->lastInsertId();
            }
        } finally {
            MarketingAiStore::query('SELECT RELEASE_LOCK(?)',[$lock]);
        }
        if ($requestId !== null) {
            $saved = MarketingAiStore::decode(MarketingAiStore::query('SELECT payload FROM marketing_ai_jobs WHERE id=?',[$job])->fetchColumn());
            if (($saved['request_hash'] ?? null) !== $payload['request_hash']) {
                throw new DomainException('This idempotency key was already used with different input.');
            }
        }
        if ($kind !== 'analysis') {
            AuditLog::write('marketing_ai.' . $kind . '_queued','marketing_ai_job',(string) $job,null,$owner);
        }
        return $job;
    }

    public static function createConversation(string $title,int $owner): int
    {
        MarketingAiStore::assertAccess($owner);
        MarketingAiStore::query('INSERT INTO marketing_ai_conversations(owner_id,title,created_at) VALUES (?,?,UTC_TIMESTAMP())',
            [$owner,MarketingAiSafety::clean(MarketingAiStore::text($title,160,true))]);
        return (int) Database::pdo()->lastInsertId();
    }

    public static function conversation(int $id,int $owner): array
    {
        $row = MarketingAiStore::query('SELECT id,title,created_at FROM marketing_ai_conversations WHERE id=? AND owner_id=?',[$id,$owner])->fetch();
        if (!$row) {
            throw new DomainException('This conversation is unavailable.');
        }
        return $row;
    }

    public static function conversations(int $owner,int $page): array
    {
        $offset = ($page-1)*25;
        return MarketingAiStore::query("SELECT id,title,created_at FROM marketing_ai_conversations WHERE owner_id=?
            ORDER BY id DESC LIMIT 25 OFFSET $offset",[$owner])->fetchAll();
    }

    public static function list(int $owner,int $page,?int $conversation = null): array
    {
        $filter = '';
        $args = [$owner];
        if ($conversation !== null) {
            self::conversation($conversation,$owner);
            $filter = ' AND conversation_id=?';
            $args[] = $conversation;
        }
        $offset = ($page-1)*25;
        $rows = MarketingAiStore::query("SELECT id,feature,kind,status,stage,attempts,created_at,started_at,finished_at,error_code,payload,result
            FROM marketing_ai_jobs WHERE owner_id=? $filter ORDER BY id DESC LIMIT 25 OFFSET $offset",$args)->fetchAll();
        foreach ($rows as &$row) {
            self::export($row);
        }
        unset($row);
        return $rows;
    }

    public static function detail(int $id, int $owner): array
    {
        $job = MarketingAiStore::query('SELECT * FROM marketing_ai_jobs WHERE id=? AND owner_id=?',[$id,$owner])->fetch();
        if (!$job) {
            throw new DomainException('This AI job is unavailable.');
        }
        self::export($job);
        $job['stages'] = MarketingAiStore::query('SELECT stage,event,detail,created_at FROM marketing_ai_stages
            WHERE job_id=? ORDER BY id DESC LIMIT 150',[$id])->fetchAll();
        return $job;
    }

    private static function export(array &$job): void
    {
        $payload = MarketingAiStore::decode($job['payload']);
        $job['question'] = $payload['question'] ?? null;
        $job['context'] = $payload['context'] ?? null;
        if (isset($payload['investigation'])) {
            $job['investigation'] = $payload['investigation'];
        }
        $job['result'] = $job['result'] === null ? null : MarketingAiStore::decode($job['result']);
        unset($job['payload'],$job['checkpoint'],$job['fingerprint'],$job['lease_until'],$job['owner_id']);
        $job['error_message'] = $job['error_code'] === null ? null : (new MarketingAiFailure($job['error_code']))->getMessage();
    }

    public static function cancel(int $id,int $owner): void
    {
        if (MarketingAiStore::query("UPDATE marketing_ai_jobs SET status='cancelled',stage='cancelled',lease_until=NULL,checkpoint=NULL,
                fingerprint=IF(JSON_EXTRACT(payload,'$.retain_fingerprint')=TRUE,fingerprint,NULL),finished_at=UTC_TIMESTAMP()
            WHERE id=? AND owner_id=? AND status IN ('queued','retry','running')",[$id,$owner])->rowCount() !== 1) {
            throw new DomainException('This active AI job is unavailable.');
        }
        self::event($id,'cancelled','cancelled');
    }

    public static function event(int $job,string $stage,string $event,?string $code = null): void
    {
        MarketingAiStore::query('INSERT INTO marketing_ai_stages(job_id,stage,event,detail,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())',
            [$job,$stage,$event,$code]);
    }

    public static function history(array $job): array
    {
        if ($job['conversation_id'] === null) {
            return [];
        }
        $rows = MarketingAiStore::query("SELECT payload,result FROM marketing_ai_jobs WHERE conversation_id=? AND owner_id=? AND id<?
            AND status='completed' AND kind='analysis' ORDER BY id DESC LIMIT 4",[$job['conversation_id'],$job['owner_id'],$job['id']])->fetchAll();
        return array_map(static fn (array $row): array => [
            'question'=>mb_substr(MarketingAiStore::decode($row['payload'])['question'] ?? '',0,800),
            'summary'=>mb_substr(MarketingAiStore::decode($row['result'])['executive_summary'] ?? '',0,1000),
        ],array_reverse($rows));
    }

    public static function scheduled(): void
    {
        if (!MarketingAiStore::global()['enabled']) {
            return;
        }
        foreach (MarketingAiStore::FEATURES as $feature) {
            $config = MarketingAiStore::feature($feature);
            if (!$config['enabled'] || $config['schedule_minutes'] === null || $config['schedule_owner'] === null) {
                continue;
            }
            $owner = $config['schedule_owner'];
            $slot = (string) intdiv(time(),60*$config['schedule_minutes']);
            $open = MarketingAiStore::query("SELECT 1 FROM marketing_ai_jobs WHERE feature=? AND owner_id=? AND
                status IN ('queued','running','retry') AND JSON_EXTRACT(payload,'$.scheduled')=TRUE LIMIT 1",[$feature,$owner]);
            if (!$open->fetchColumn()) {
                try {
                    self::queue('analysis',['feature'=>$feature,'question'=>$config['schedule_question']],$owner,'schedule:' . $slot);
                } catch (MarketingAiFailure | InvalidArgumentException | DomainException) {
                    // Revoked permissions and disabled schedules never create another job.
                }
            }
        }
    }
}
