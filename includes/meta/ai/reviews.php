<?php

declare(strict_types=1);

final class MarketingAiReviews
{
    private const TRANSITIONS = [
        'pending_review'=>['accepted','rejected'], 'accepted'=>['completed','rejected'],
        'rejected'=>[], 'completed'=>[],
    ];

    private const ROWS = " FROM marketing_ai_jobs j
        JOIN JSON_TABLE(j.result,'$.recommended_actions[*]' COLUMNS (ordinal FOR ORDINALITY)) item";
    private const ACTION = "JSON_EXTRACT(j.result,CONCAT('$.recommended_actions[',item.ordinal-1,']'))";
    private const STATUS = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.result,
        CONCAT('$.recommended_actions[',item.ordinal-1,'].review.status'))),'pending_review')";

    public static function totals(array $range, ?int $owner): array
    {
        [$where,$arguments] = self::filter($range,$owner);
        $counts = array_fill_keys(array_keys(self::TRANSITIONS),0);
        $rows = MarketingAiStore::query('SELECT ' . self::STATUS . ' AS review_status,COUNT(*) AS n'
            . self::ROWS . "$where GROUP BY review_status",$arguments)->fetchAll();
        foreach ($rows as $row) {
            $counts[$row['review_status']] = (int) $row['n'];
        }
        return ['total'=>array_sum($counts),'by_status'=>$counts];
    }

    public static function listing(array $input,int $owner,int $page): array
    {
        MarketingAiStore::assertAccess($owner);
        $range = MarketingAiWorkspace::range($input);
        [$where,$arguments] = self::filter($range,$owner);
        foreach (['status'=>self::STATUS,'job_id'=>'j.id'] as $key=>$field) {
            if (isset($input[$key])) {
                $where .= " AND $field=?";
                $arguments[] = $key === 'status' ? MarketingAiStore::choice($input[$key],array_keys(self::TRANSITIONS)) :
                    MarketingAiStore::id($input[$key]);
            }
        }
        $offset = ($page-1)*25;
        $total = (int) MarketingAiStore::query('SELECT COUNT(*)' . self::ROWS . $where,$arguments)->fetchColumn();
        $rows = MarketingAiStore::query("SELECT j.id AS job_id,j.feature,j.finished_at AS generated_at,
            JSON_EXTRACT(j.payload,'$.investigation') AS investigation,item.ordinal-1 AS action_index,"
            . self::ACTION . ' AS action' . self::ROWS . "$where ORDER BY j.finished_at DESC,j.id DESC,item.ordinal
            LIMIT 25 OFFSET $offset",$arguments)->fetchAll();
        foreach ($rows as &$row) {
            $row['investigation'] = $row['investigation'] === null ? null : MarketingAiStore::decode($row['investigation']);
            $row['action'] = MarketingAiStore::decode($row['action']);
            $row['review'] = self::review($row['action']);
            unset($row['action']['review']);
        }
        unset($row);
        return ['period'=>MarketingAiWorkspace::period($range),'rows'=>$rows,'total'=>$total,'page'=>$page,'page_size'=>25];
    }

    public static function transition(array $input,int $owner): array
    {
        MarketingAiStore::assertAccess($owner);
        $job = MarketingAiStore::id($input['job_id'] ?? null);
        $index = MarketingAiStore::int($input['action_index'] ?? null,0,15);
        $from = MarketingAiStore::choice($input['expected_status'] ?? null,array_keys(self::TRANSITIONS));
        $to = MarketingAiStore::choice($input['status'] ?? null,array_keys(self::TRANSITIONS));
        $reason = MarketingAiSafety::clean(MarketingAiStore::text($input['reason'] ?? '',400));
        if (!in_array($to,self::TRANSITIONS[$from],true)) {
            throw new DomainException('This recommendation transition is unavailable.');
        }
        return Database::transaction(static function () use ($job,$index,$owner,$from,$to,$reason): array {
            $raw = MarketingAiStore::query("SELECT result FROM marketing_ai_jobs
                WHERE id=? AND owner_id=? AND kind='analysis' AND status='completed' FOR UPDATE",[$job,$owner])->fetchColumn();
            $result = MarketingAiStore::decode($raw === false ? null : $raw);
            $action = $result['recommended_actions'][$index] ?? null;
            if (!is_array($action)) {
                throw new DomainException('This recommendation is unavailable.');
            }
            $review = self::review($action);
            if ($review['status'] === $to) {
                return ['job_id'=>$job,'action_index'=>$index,'review'=>$review];
            }
            if ($review['status'] !== $from) {
                throw new DomainException('The recommendation status changed.');
            }
            $at = gmdate('Y-m-d H:i:s');
            $review['history'][] = ['from'=>$from,'to'=>$to,'admin_id'=>$owner,'changed_at_utc'=>$at,'reason'=>$reason];
            $review['status'] = $to;
            $review['updated_at_utc'] = $at;
            $review['updated_by'] = $owner;
            MarketingAiStore::query('UPDATE marketing_ai_jobs SET result=JSON_SET(result,?,CAST(? AS JSON)) WHERE id=?',
                ["$.recommended_actions[$index].review",MarketingAiStore::json($review),$job]);
            AuditLog::write('marketing_ai.recommendation_reviewed','marketing_ai_job',(string) $job,
                ['action_index'=>$index,'from'=>$from,'to'=>$to],$owner);
            return ['job_id'=>$job,'action_index'=>$index,'review'=>$review];
        });
    }

    private static function review(array $action): array
    {
        return $action['review'] ?? ['status'=>'pending_review','updated_at_utc'=>null,'updated_by'=>null,'history'=>[]];
    }

    private static function filter(array $range,?int $owner): array
    {
        $where = " WHERE j.kind='analysis' AND j.status='completed' AND j.finished_at>=? AND j.finished_at<?";
        $arguments = [$range['utc_start'],$range['utc_end']];
        if ($owner !== null) {
            $where .= ' AND j.owner_id=?';
            $arguments[] = $owner;
        }
        return [$where,$arguments];
    }
}
