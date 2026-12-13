<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';

try {
    if (!WebsiteAnalytics::ready()) {
        throw new RuntimeException('Website analytics migration unavailable.');
    }
    $pdo = Database::pdo();
    $events = WebsiteAnalyticsSettings::days('event_days');
    $analytics = WebsiteAnalyticsSettings::days('analytics_days');
    $touch = WebsiteAnalyticsSettings::days('attribution_days');
    $deadline = hrtime(true) + 20_000_000_000;
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 2');
    foreach ([
        'events' => "DELETE FROM website_funnel_events WHERE occurred_at < UTC_TIMESTAMP(6) - INTERVAL $events DAY ORDER BY occurred_at, id LIMIT 500",
        'snapshots' => "DELETE FROM website_order_attribution WHERE created_at < UTC_TIMESTAMP(6) - INTERVAL $analytics DAY ORDER BY created_at, order_id LIMIT 500",
        'visits' => "DELETE FROM website_visits WHERE started_at < UTC_TIMESTAMP(6) - INTERVAL $analytics DAY ORDER BY started_at, id LIMIT 250",
        'visitors' => "DELETE FROM website_visitors WHERE last_seen_at < UTC_TIMESTAMP(6) - INTERVAL $analytics DAY ORDER BY last_seen_at LIMIT 250",
    ] as $name => $sql) {
        $removed = 0;
        do {
            $count = $pdo->exec($sql);
            $removed += $count;
        } while ($count > 0 && hrtime(true) < $deadline);
        echo "$name=$removed\n";
    }

    $stmt = $pdo->query("SELECT id, marketing_touches FROM website_visitors
        WHERE oldest_touch_at < UTC_TIMESTAMP(6) - INTERVAL $touch DAY ORDER BY oldest_touch_at LIMIT 250");
    $write = $pdo->prepare('UPDATE website_visitors SET marketing_touches = ?, oldest_touch_at = ?
        WHERE id = ? AND marketing_touches = CAST(? AS JSON)');
    $pruned = 0;
    foreach ($stmt as $row) {
        if (hrtime(true) >= $deadline) {
            break;
        }
        $items = WebsiteAttribution::updateTouches(json_decode($row['marketing_touches'], true) ?: [], null, time(), $touch);
        $write->execute([
            $items !== [] ? json_encode($items, JSON_THROW_ON_ERROR) : null,
            $items !== [] ? gmdate('Y-m-d H:i:s', $items[0]['at']) : null,
            $row['id'], $row['marketing_touches'],
        ]);
        $pruned += $write->rowCount();
    }
    echo "touch_histories_pruned=$pruned\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Website analytics cleanup could not complete. Check migration and database connectivity.\n");
    exit(1);
}
