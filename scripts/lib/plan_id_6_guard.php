<?php

declare(strict_types=1);

/**
 * Disposable tests must never mutate production plan id 6 when present.
 */
function test_subscription_plan_id_6_untouched(PDO $pdo, callable $ok): void
{
    $row = $pdo->query('SELECT id, name, price FROM subscription_plans WHERE id = 6 LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        $ok(true, 'plan id 6 not in disposable import (fixtures use other ids)');

        return;
    }
    $name = (string) ($row['name'] ?? '');
    $fixtureMarkers = ['P2-BROWSER-', 'H6 Plan ', 'Zone Cost ', 'P2R Plan ', 'P2 '];
    foreach ($fixtureMarkers as $marker) {
        if (str_contains($name, $marker)) {
            $ok(false, 'plan id 6 must not be overwritten by disposable fixtures');

            return;
        }
    }
    $ok(true, 'plan id 6 present and not renamed by Phase 2 fixtures');
}