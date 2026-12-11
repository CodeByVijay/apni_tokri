<?php

declare(strict_types=1);

/**
 * Read-only uploads / media orphan audit.
 *
 * Classifies files under uploads/ (and optional scan roots) against DB and settings references.
 * Does NOT delete, move, or update anything.
 *
 * CLI:
 *   php scripts/audit-uploads-orphans.php
 *   php scripts/audit-uploads-orphans.php --json=/path/report.json
 *   php scripts/audit-uploads-orphans.php --include-soft-deleted-media
 *
 * Production: run on server with production config.local.php (owner-approved).
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$opts = getopt('', ['json:', 'include-soft-deleted-media', 'help']);

if (isset($opts['help'])) {
    fwrite(STDOUT, "Usage: php scripts/audit-uploads-orphans.php [--json=path] [--include-soft-deleted-media]\n");
    exit(0);
}

$includeSoftDeletedMedia = isset($opts['include-soft-deleted-media']);

/**
 * @return list<string> Relative paths without leading slash, no query string.
 */
function normalize_media_path(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $path = $raw;
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        $u = parse_url($path, PHP_URL_PATH);
        $path = is_string($u) ? $u : '';
    }
    $path = ltrim($path, '/');
    if ($path === '') {
        return null;
    }
    if (str_contains($path, '?')) {
        $path = strstr($path, '?', true) ?: $path;
    }

    return $path;
}

/** @param array<string, true> $into */
function add_path(?string $path, array &$into, string $source): void
{
    if ($path === null) {
        return;
    }
    $into[$path] = true;
}

$pdo = Database::pdo();
$referenced = [];
$refDetail = [];

$queries = [
    'product_images.file_path' => 'SELECT DISTINCT file_path FROM product_images WHERE file_path IS NOT NULL AND file_path <> \'\'',
    'categories.image_path' => 'SELECT DISTINCT image_path FROM categories WHERE image_path IS NOT NULL AND image_path <> \'\'',
    'product_review_photos.file_path' => 'SELECT DISTINCT file_path FROM product_review_photos WHERE file_path IS NOT NULL AND file_path <> \'\'',
];

$mediaSql = $includeSoftDeletedMedia
    ? 'SELECT DISTINCT file_path FROM media_assets WHERE file_path IS NOT NULL AND file_path <> \'\''
    : 'SELECT DISTINCT file_path FROM media_assets WHERE deleted_at IS NULL AND file_path IS NOT NULL AND file_path <> \'\'';
$queries['media_assets.file_path'] = $mediaSql;

foreach ($queries as $label => $sql) {
  try {
      $stmt = $pdo->query($sql);
      if ($stmt === false) {
          continue;
      }
      while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
          $p = normalize_media_path((string) $row[0]);
          if ($p !== null) {
              add_path($p, $referenced, $label);
              $refDetail[$p][$label] = true;
          }
      }
  } catch (Throwable $e) {
      fwrite(STDERR, "WARN: skipped {$label}: {$e->getMessage()}\n");
  }
}

// App settings that store branding / homepage trust image paths.
$settingKeys = [
    'branding.logo_path',
    'branding.footer_logo_path',
    'branding.favicon_path',
    'branding.og_image_path',
];
try {
    $in = implode(',', array_fill(0, count($settingKeys), '?'));
    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ({$in})");
    $stmt->execute($settingKeys);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $p = normalize_media_path((string) ($row['setting_value'] ?? ''));
        if ($p !== null) {
            add_path($p, $referenced, 'app_settings.' . $row['setting_key']);
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, "WARN: app_settings branding: {$e->getMessage()}\n");
}

// Homepage trust blocks JSON (image_path fields).
try {
    $stmt = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'homepage.trust_blocks' LIMIT 1");
    $json = $stmt ? $stmt->fetchColumn() : false;
    if (is_string($json) && $json !== '') {
        $data = json_decode($json, true);
        if (is_array($data)) {
            $walk = static function (mixed $node) use (&$walk, &$referenced, &$refDetail): void {
                if (!is_array($node)) {
                    return;
                }
                foreach ($node as $k => $v) {
                    if ($k === 'image_path' && is_string($v)) {
                        $p = normalize_media_path($v);
                        if ($p !== null) {
                            add_path($p, $referenced, 'homepage.trust_blocks');
                        }
                    } else {
                        $walk($v);
                    }
                }
            };
            $walk($data);
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, "WARN: homepage.trust_blocks: {$e->getMessage()}\n");
}

// Generic JSON scan for path-like strings in app_settings (CMS-like payloads).
try {
    $stmt = $pdo->query('SELECT setting_key, setting_value FROM app_settings WHERE setting_value LIKE \'%uploads/%\' OR setting_value LIKE \'%assets/images/%\'');
    if ($stmt) {
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $val = (string) ($row['setting_value'] ?? '');
            if (preg_match_all('#(?:uploads|assets/images)/[a-zA-Z0-9/_.-]+#', $val, $m)) {
                foreach ($m[0] as $match) {
                    $p = normalize_media_path($match);
                    if ($p !== null) {
                        add_path($p, $referenced, 'app_settings.scan.' . $row['setting_key']);
                    }
                }
            }
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, "WARN: app_settings scan: {$e->getMessage()}\n");
}

// Optional tables (ignore if missing).
$optional = [
    'testimonials.file_path' => 'SELECT DISTINCT file_path FROM testimonials WHERE file_path IS NOT NULL AND file_path <> \'\'',
    'subscription_plan_images' => 'SELECT DISTINCT image_path FROM subscription_menu_plans WHERE image_path IS NOT NULL AND image_path <> \'\'',
];
foreach ($optional as $label => $sql) {
    try {
        $stmt = $pdo->query($sql);
        if ($stmt) {
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                $p = normalize_media_path((string) $row[0]);
                if ($p !== null) {
                    add_path($p, $referenced, $label);
                }
            }
        }
    } catch (Throwable) {
        // table/column may not exist on older schema
    }
}

$scanRoots = [
    APNI_TOKRI_ROOT . '/uploads',
    APNI_TOKRI_ROOT . '/assets/images/categories',
    APNI_TOKRI_ROOT . '/assets/images/branding',
];

$diskFiles = [];
foreach ($scanRoots as $root) {
    if (!is_dir($root)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $full = $file->getPathname();
        $rel = ltrim(str_replace(APNI_TOKRI_ROOT . DIRECTORY_SEPARATOR, '', $full), '/');
        $rel = str_replace(DIRECTORY_SEPARATOR, '/', $rel);
        if (basename($rel) === '.gitkeep' || basename($rel) === '.htaccess') {
            continue;
        }
        $diskFiles[$rel] = (int) $file->getSize();
    }
}

$missingOnDisk = [];
foreach (array_keys($referenced) as $path) {
    if (!str_starts_with($path, 'uploads/') && !str_starts_with($path, 'assets/images/')) {
        continue;
    }
    $full = APNI_TOKRI_ROOT . '/' . $path;
    if (!is_file($full)) {
        $missingOnDisk[] = $path;
    }
}

$referencedUploads = array_filter(
    array_keys($referenced),
    static fn (string $p): bool => str_starts_with($p, 'uploads/')
);
$referencedUploadSet = array_fill_keys($referencedUploads, true);

$orphanCandidates = [];
foreach ($diskFiles as $rel => $size) {
    if (!str_starts_with($rel, 'uploads/')) {
        continue;
    }
    if (!isset($referencedUploadSet[$rel])) {
        $orphanCandidates[$rel] = $size;
    }
}

// Shared path: referenced by media_assets but not product_images still counts as referenced (already in $referenced).

ksort($orphanCandidates);
sort($missingOnDisk);

$orphanBytes = array_sum($orphanCandidates);
$report = [
    'generated_at' => gmdate('c'),
    'app_env' => (string) (App::config()['app']['env'] ?? ''),
    'referenced_path_count' => count($referenced),
    'disk_upload_file_count' => count(array_filter(array_keys($diskFiles), static fn ($p) => str_starts_with($p, 'uploads/'))),
    'orphan_candidate_count' => count($orphanCandidates),
    'orphan_candidate_bytes' => $orphanBytes,
    'missing_referenced_file_count' => count($missingOnDisk),
    'orphan_candidates' => $orphanCandidates,
    'missing_referenced_files' => $missingOnDisk,
    'notes' => [
        'Orphan candidates are NOT safe to delete without manual review.',
        'Paths may be referenced in CMS HTML, invoices, emails, or legacy columns not scanned.',
        'Re-run on production with the same script; compare orphan list across envs.',
        'Age, extension, and absence from product_images alone do not imply orphan status.',
    ],
];

echo "=== Uploads orphan audit (read-only) ===\n";
echo 'Referenced paths: ' . $report['referenced_path_count'] . "\n";
echo 'Files under uploads/: ' . $report['disk_upload_file_count'] . "\n";
echo 'Orphan candidates: ' . $report['orphan_candidate_count'] . ' (' . round($orphanBytes / 1024 / 1024, 2) . " MiB)\n";
echo 'Referenced but missing on disk: ' . $report['missing_referenced_file_count'] . "\n";

if ($orphanCandidates !== []) {
    echo "\n--- Orphan candidates (first 40) ---\n";
    $i = 0;
    foreach ($orphanCandidates as $path => $size) {
        echo $path . ' (' . $size . " bytes)\n";
        if (++$i >= 40) {
            if (count($orphanCandidates) > 40) {
                echo '... and ' . (count($orphanCandidates) - 40) . " more\n";
            }
            break;
        }
    }
}

if ($missingOnDisk !== []) {
    echo "\n--- Referenced but missing (first 20) ---\n";
    foreach (array_slice($missingOnDisk, 0, 20) as $path) {
        echo $path . "\n";
    }
}

if (isset($opts['json'])) {
    file_put_contents((string) $opts['json'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo "\nWrote JSON: {$opts['json']}\n";
}

exit(0);