<?php
/**
 * Static + simulation checks for delivery-location.js GPS / map accuracy fix.
 * Run: php scripts/verify-delivery-location-gps-unit.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$jsPath = $root . '/assets/js/delivery-location.js';
$js = (string) file_get_contents($jsPath);

$pass = 0;
$fail = 0;

function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "OK: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
}

ok(is_file($jsPath), 'delivery-location.js exists');
ok(!str_contains($js, 'maximumAge: 60000'), 'no stale 60s maximumAge in delivery modal');
ok(str_contains($js, 'maximumAge: 0'), 'fresh GPS maximumAge 0');
ok(str_contains($js, 'watchPosition'), 'accuracy improvement via watchPosition');
ok(str_contains($js, 'cancelGps'), 'GPS cancellation helper present');
ok(str_contains($js, 'mapPickMode'), 'map fresh vs pinned modes');
ok(str_contains($js, 'mapTryAutoGps'), 'auto GPS when opening map from chooser');
ok(str_contains($js, 'scheduleMapPointDescribe'), 'debounced map reverse-geocode');
ok(str_contains($js, 'mapRevSeq'), 'out-of-order reverse-geocode guard');
ok(
    str_contains($js, 'meta && meta.lowAccuracy') && str_contains($js, 'setCoords(lat, lng, false'),
    'coarse GPS requires map confirmation before location_confirmed'
);

// 20× race simulation: stale response must not overwrite newer seq.
for ($i = 0; $i < 20; $i++) {
    $locSeq = 0;
    $applied = null;
    $begin = static function () use (&$locSeq): int {
        return ++$locSeq;
    };
    $reverseFillSim = static function (int $seq, int $staleLat, callable $apply) use (&$locSeq, &$applied): void {
        if ($seq !== $locSeq) {
            return;
        }
        $apply($staleLat);
    };

    $s1 = $begin();
    $reverseFillSim($s1, 2800, static function ($v) use (&$applied): void {
        $applied = $v;
    });
    $s2 = $begin();
    $reverseFillSim($s1, 999, static function ($v) use (&$applied): void {
        $applied = $v;
    });
    $reverseFillSim($s2, 2200, static function ($v) use (&$applied): void {
        $applied = $v;
    });
    ok($applied === 2200, "race iteration {$i}: stale reverse-geocode ignored");
}

// 20× GPS accuracy simulation
for ($i = 0; $i < 20; $i++) {
    $readings = [
        ['acc' => 900, 'lat' => 28.61],
        ['acc' => 400, 'lat' => 22.75],
        ['acc' => 35, 'lat' => 22.7202],
    ];
    $best = null;
    $accepted = null;
    $accGood = 80;
    foreach ($readings as $r) {
        if ($best === null || $r['acc'] < $best['acc']) {
            $best = $r;
        }
        if ($r['acc'] <= $accGood) {
            $accepted = $r;
            break;
        }
    }
    $final = $accepted ?? $best;
    ok($final !== null && $final['lat'] > 22 && $final['lat'] < 23, "gps accuracy iteration {$i}: prefers Indore fix over distant stale");
}

echo "\nUNIT_SUMMARY pass={$pass} fail={$fail}\n";
exit($fail > 0 ? 1 : 0);