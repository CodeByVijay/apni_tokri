<?php

declare(strict_types=1);

/**
 * Rebuild docs CSVs from live production price suggestions (post save_pricing_calc).
 * Env: VT_ADMIN_EMAIL, VT_ADMIN_PASS; optional VT_BASE_URL
 */

$root = dirname(__DIR__, 2);
require_once $root . '/storage/indore-audit-raw/launch_matrix_data.php';
function allLaunchProductIds(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $ids = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $ids[(int) $s['pid']] = true;
    }
    foreach (array_keys($LAUNCH_RTC) as $p) {
        $ids[(int) $p] = true;
    }
    ksort($ids);

    return array_keys($ids);
}

$base = rtrim(getenv('VT_BASE_URL') ?: 'https://veggietokri.com', '/');
$email = getenv('VT_ADMIN_EMAIL') ?: '';
$pass = getenv('VT_ADMIN_PASS') ?: '';
if ($email === '' || $pass === '') {
    fwrite(STDERR, "Set VT_ADMIN_EMAIL and VT_ADMIN_PASS\n");
    exit(1);
}

final class ExportHttp
{
    private string $cookieFile;
    public ?string $csrf = null;

    public function __construct(private string $base)
    {
        $this->cookieFile = sys_get_temp_dir() . '/vt_export_' . getmypid() . '.txt';
    }

    public function __destruct()
    {
        @unlink($this->cookieFile);
    }

    public function get(string $path): string
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 180,
        ]);
        $r = (string) curl_exec($ch);
        curl_close($ch);
        if (preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $r, $m)) {
            $this->csrf = $m[1];
        }

        return $r;
    }

    public function postBin(string $path, array $fields): string
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_TIMEOUT => 300,
        ]);
        $r = (string) curl_exec($ch);
        curl_close($ch);

        return $r;
    }

    public function login(string $email, string $pass): void
    {
        $this->get('/admin/login.php');
        if ($this->csrf === null) {
            $this->get('/admin/login');
        }
        $this->postBin('/admin/login.php', [
            '_csrf_token' => $this->csrf,
            'email' => $email,
            'password' => $pass,
        ]);
    }
}

function packNorm(string $s): string
{
    $s = strtolower(trim(html_entity_decode($s)));
    $s = preg_replace('/\s+/', '', $s) ?? $s;

    return $s;
}

function roundUp59(float $min): float
{
    if ($min <= 0) {
        return 0.0;
    }
    $rupees = (int) ceil($min - 1e-9);
    while ($rupees % 10 !== 5 && $rupees % 10 !== 9) {
        ++$rupees;
    }

    return (float) $rupees;
}

/** @return list<array<string, mixed>> */
function parseReviewRows(string $html, int $productId): array
{
    $rows = [];
    if (!preg_match_all(
        '#data-review-row="(\d+)"#',
        $html,
        $ids
    )) {
        return $rows;
    }
    foreach ($ids[1] as $sid) {
        $chunk = '';
        if (preg_match(
            '#data-review-row="' . preg_quote($sid, '#') . '".*?</tr>#is',
            $html,
            $m
        )) {
            $chunk = $m[0];
        }
        $variant = '';
        if (preg_match('#at-pricing-ident__variant[^>]*>([^<]+)#', $chunk, $vm)) {
            $variant = trim(html_entity_decode($vm[1]));
        } elseif (preg_match('#data-label="Pack size"[^>]*>.*?<strong[^>]*>([^<]+)</strong>#is', $chunk, $vm2)) {
            $variant = trim(html_entity_decode($vm2[1]));
        } elseif (preg_match('#aria-label="Select ([^"]+)"#', $chunk, $am)) {
            $variant = trim(preg_replace('/^[^–]+–\s*/u', '', html_entity_decode($am[1])) ?? '');
        }
        $sku = '';
        if (preg_match('#at-pricing-ident__sku[^>]*>([^<]+)#i', $chunk, $sm)) {
            $sku = trim($sm[1]);
        }
        $totalCost = null;
        if (preg_match('#data-label="Total cost"[^>]*>.*?at-pricing-money[^>]*>₹([0-9,]+\.?[0-9]*)#is', $chunk, $cm)) {
            $totalCost = (float) str_replace(',', '', $cm[1]);
        }
        $suggested = null;
        if (preg_match('#data-label="Suggested price"[^>]*>.*?at-pricing-money[^>]*>₹([0-9,]+\.?[0-9]*)#is', $chunk, $gm)) {
            $suggested = (float) str_replace(',', '', $gm[1]);
        }
        $rows[] = [
            'product_id' => $productId,
            'suggestion_id' => (int) $sid,
            'variant_name' => $variant,
            'sku' => $sku,
            'total_cost_inr' => $totalCost,
            'suggested_inr' => $suggested,
            'source' => 'PRODUCTION_CONFIGURED',
        ];
    }

    return $rows;
}

/** @return list<array{pid:int,variant:string,sku:string,g:int}> */
function launchVariantIndex(): array
{
    global $LAUNCH_SINGLES, $LAUNCH_RTC;
    $idx = [];
    foreach ($LAUNCH_SINGLES as $s) {
        $idx[] = ['pid' => (int) $s['pid'], 'variant' => $s['variant'], 'sku' => $s['sku'], 'g' => (int) $s['g']];
    }
    foreach ($LAUNCH_RTC as $pid => $def) {
        foreach ($def['variants'] as $v) {
            $idx[] = ['pid' => (int) $pid, 'variant' => $v['name'], 'sku' => $v['sku'], 'g' => (int) $v['g']];
        }
    }

    return $idx;
}

$http = new ExportHttp($base);
$http->login($email, $pass);

$xlsxBody = $http->postBin('/admin/products/bulk-export.php', [
    '_csrf_token' => $http->csrf,
    'action' => 'export',
    'scope' => 'all',
    'export_format' => 'xlsx',
]);
$exportPath = $root . '/storage/indore-audit-raw/production-catalogue-post-launch-config-' . date('Y-m-d') . '.xlsx';
file_put_contents($exportPath, $xlsxBody);
require_once $root . '/includes/spreadsheet/simple_xlsx.php';
$sheets = SimpleXlsx::read($exportPath);
file_put_contents(
    $root . '/storage/indore-audit-raw/catalogue-sheets-post-launch-config.json',
    json_encode($sheets, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
);

$allCost = [];
$allPrice = [];
$matrix = launchVariantIndex();
$skuMap = [];
foreach ($matrix as $m) {
    $u = strtoupper($m['sku']);
    $skuMap[$u] = $m;
    if (preg_match('/-(\d+)G$/', $u, $xm)) {
        $skuMap[preg_replace('/G$/', '', $u)] = $m;
    } else {
        $skuMap[$u . 'G'] = $m;
    }
    if (preg_match('/-(\d+)000$/', $u)) {
        $skuMap[preg_replace('/000$/', 'KG', $u)] = $m;
    }
}

$pids = allLaunchProductIds();
foreach ($pids as $pid) {
    $html = $http->get('/admin/products/edit.php?id=' . $pid . '#pricing');
    $nameToSku = [];
    if (preg_match_all('/name="variant_name\[\]"[^>]*value="([^"]*)"/', $html, $vn)
        && preg_match_all('/name="variant_sku\[\]"[^>]*value="([^"]*)"/', $html, $vs)) {
        foreach ($vn[1] as $i => $name) {
            $name = trim(html_entity_decode($name));
            $skuVal = trim($vs[1][$i] ?? '');
            if ($name !== '' && $skuVal !== '') {
                $nameToSku[strtolower(preg_replace('/\s+/', '', $name) ?? '')] = $skuVal;
            }
        }
    }
    $reviews = parseReviewRows($html, $pid);
    $pname = '';
    if (preg_match('/name="name"[^>]*value="([^"]*)"/', $html, $nm)) {
        $pname = html_entity_decode($nm[1]);
    }
    foreach ($reviews as $r) {
        if ($r['sku'] === '' && $r['variant_name'] !== '') {
            $key = packNorm($r['variant_name']);
            $r['sku'] = $nameToSku[$key] ?? '';
            if ($r['sku'] === '') {
                foreach ($matrix as $m) {
                    if ((int) $m['pid'] === $pid && packNorm($m['variant']) === $key) {
                        $r['sku'] = $m['sku'];
                        break;
                    }
                }
            }
        }
        $sku = strtoupper((string) $r['sku']);
        $skuAlt = preg_replace('/-(\d+)KG$/i', '-${1}000', $sku);
        $meta = $skuMap[$sku] ?? $skuMap[preg_replace('/G$/', '', $sku)] ?? ($skuAlt !== $sku ? ($skuMap[$skuAlt] ?? null) : null);
        if ($meta === null) {
            continue;
        }
        $cost = $r['total_cost_inr'];
        if ($cost === null) {
            continue;
        }
        $allCost[] = [
            $pid,
            $pname,
            $r['variant_name'],
            $r['sku'],
            $meta['g'] ?? '',
            'PRODUCTION_CALC',
            '',
            '',
            '',
            '',
            '',
            $cost,
            'PRODUCTION_CONFIGURED',
            '',
        ];
        foreach ([25, 30, 35] as $margin) {
            $unrounded = $cost / (1 - $margin / 100);
            $allPrice[] = [
                $pid,
                $pname,
                $r['variant_name'],
                $r['sku'],
                $margin,
                $cost,
                round($unrounded, 2),
                roundUp59($unrounded),
                'NOT_PUBLISHED',
            ];
        }
    }
}

global $OWNER_REVIEW_RECIPE_PIDS;
foreach ($matrix as $m) {
  $pid = (int) $m['pid'];
  if (!in_array($pid, $OWNER_REVIEW_RECIPE_PIDS, true)) {
      continue;
  }
  $pname = '';
  foreach ($allCost as $row) {
      if ((int) $row[0] === $pid) {
          $pname = (string) $row[1];
          break;
      }
  }
  if ($pname === '') {
      foreach ($sheets['Products'] ?? [] as $i => $prow) {
          if ($i === 0) {
              continue;
          }
          if ((string) ($prow[0] ?? '') === (string) $pid || (string) ($prow[1] ?? '') === (string) $pid) {
              $pname = (string) ($prow[2] ?? $prow[1] ?? '');
              break;
          }
      }
  }
  $allCost[] = [
      $pid,
      $pname,
      $m['variant'],
      $m['sku'],
      $m['g'],
      'RTC_OWNER_REVIEW',
      '',
      '',
      '',
      '',
      '',
      '',
      'AWAITING_RTC_RECIPE_APPROVAL',
      'RTC',
  ];
}

$costOut = $root . '/docs/INDORE_LAUNCH_FINAL_COSTING.csv';
$priceOut = $root . '/docs/INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv';
$fh = fopen($costOut, 'w');
fputcsv($fh, ['product_id', 'product_name', 'variant_name', 'sku', 'finished_g', 'material_or_mix', 'wastage_note',
    'raw_material_cost', 'labour_cost', 'packaging_cost', 'other_processing', 'total_cost_inr', 'recipe_status', 'product_type', 'data_source']);
foreach ($allCost as $row) {
    $source = $row[12] === 'AWAITING_RTC_RECIPE_APPROVAL' ? 'AWAITING_RTC_RECIPE_APPROVAL' : 'PRODUCTION_SAVED_SUGGESTION';
    $row[] = $source;
    fputcsv($fh, $row);
}
fclose($fh);

$fh = fopen($priceOut, 'w');
fputcsv($fh, ['product_id', 'product_name', 'variant_name', 'sku', 'target_margin_pct', 'total_cost_inr',
    'unrounded_sell_inr', 'end59_suggested_inr', 'publish_status', 'data_source']);
foreach ($allPrice as $row) {
    $row[] = 'PRODUCTION_SAVED_SUGGESTION';
    fputcsv($fh, $row);
}
fclose($fh);

echo "Export: $exportPath\nCost rows: " . count($allCost) . "\nPrice rows: " . count($allPrice) . "\n";