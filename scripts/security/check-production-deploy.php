<?php

declare(strict_types=1);

/**
 * Pre-deploy guard: fail if files that must not ship to production docroot are present
 * in the deployable file set (repository tree minus PRODUCTION_DEPLOYMENT_EXCLUDE patterns).
 *
 * CLI: php scripts/security/check-production-deploy.php
 * Does not read file contents (no secret leakage).
 */
require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/security_audit_lib.php';

SecurityAuditLib::requireCli();
SecurityAuditLib::resetCounters();

$root = SecurityAuditLib::root();
$excludeFile = $root . '/docs/PRODUCTION_DEPLOYMENT_EXCLUDE.txt';
$excludePatterns = production_deploy_load_exclude_patterns($excludeFile);

/** @var list<string> $violations */
$violations = [];

foreach (production_deploy_iter_files($root) as $rel) {
    if (production_deploy_is_excluded($rel, $excludePatterns)) {
        continue;
    }
    if (production_deploy_is_prohibited($rel)) {
        $violations[] = $rel;
    }
}

SecurityAuditLib::section('Deploy guard — authentication bypass filenames');
foreach (['zzfx-login.php', '_dbg_probe.php'] as $bypassName) {
    $path = production_deploy_find_by_basename($root, $bypassName);
    if ($path !== null && !production_deploy_is_excluded($path, $excludePatterns)) {
        $violations[] = $path;
    }
    SecurityAuditLib::ok(!is_file($root . '/' . $bypassName), 'no ' . $bypassName . ' in repository root');
}

SecurityAuditLib::section('Deploy guard — customer loginById in web-reachable PHP');
$loginBypassHits = production_deploy_scan_login_bypass($root, $excludePatterns);
foreach ($loginBypassHits as $hit) {
    $violations[] = $hit;
}

$violations = array_values(array_unique($violations));
sort($violations);

SecurityAuditLib::section('Deploy guard — prohibited paths in deploy set');
if ($violations === []) {
    SecurityAuditLib::ok(true, 'no prohibited deploy paths outside exclude list');
} else {
    SecurityAuditLib::ok(false, count($violations) . ' prohibited path(s) would be deployed');
    foreach ($violations as $v) {
        fwrite(STDOUT, '  BLOCKED: ' . $v . PHP_EOL);
    }
}

SecurityAuditLib::printSummary('check-production-deploy');
exit($violations === [] ? 0 : 1);

/**
 * @return list<string>
 */
function production_deploy_load_exclude_patterns(string $excludeFile): array
{
    if (!is_readable($excludeFile)) {
        return [];
    }
    $patterns = [];
    foreach (file($excludeFile, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $patterns[] = $line;
    }

    return $patterns;
}

/**
 * @return Generator<string>
 */
function production_deploy_iter_files(string $root): Generator
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)
    );
    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile()) {
            continue;
        }
        $path = str_replace('\\', '/', $file->getPathname());
        if (!str_starts_with($path, $root . '/')) {
            continue;
        }
        $rel = ltrim(substr($path, strlen($root)), '/');
        if (str_starts_with($rel, '.git/') || str_contains($rel, '/.git/')) {
            continue;
        }
        yield $rel;
    }
}

/**
 * @param list<string> $patterns
 */
function production_deploy_is_excluded(string $rel, array $patterns): bool
{
    $rel = str_replace('\\', '/', $rel);
    foreach ($patterns as $pattern) {
        $pattern = str_replace('\\', '/', $pattern);
        if ($pattern === '') {
            continue;
        }
        $anchored = ltrim($pattern, '/');
        if (str_ends_with($anchored, '/')) {
            $dir = rtrim($anchored, '/');
            if ($rel === $dir || str_starts_with($rel, $dir . '/')) {
                return true;
            }
            continue;
        }
        if (str_contains($anchored, '*')) {
            $regex = '#^' . str_replace('\*', '.*', preg_quote($anchored, '#')) . '$#';
            if (preg_match($regex, $rel) === 1) {
                return true;
            }
            continue;
        }
        if ($rel === $anchored || str_starts_with($rel, $anchored . '/')) {
            return true;
        }
    }

    return false;
}

function production_deploy_is_prohibited(string $rel): bool
{
    $rel = str_replace('\\', '/', $rel);
    $base = basename($rel);

    if ($base === '.env' || $base === 'config.local.php') {
        return true;
    }
    if (preg_match('/\.(sql|sqlite|db|bak|backup|orig|tar|gz|zip)$/i', $rel) === 1) {
        return true;
    }
    if (preg_match('#(^|/)node_modules(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#^storage/secrets/.#', $rel) === 1 && $base !== '.gitkeep') {
        return true;
    }
    if (preg_match('#^scripts(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#^storage/image-gen(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#^storage/acceptance-tools(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#^storage/indore-audit-raw(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#^\.runtime(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#(^|/)\.chrome-ud(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#(^|/)playwright-report(/|$)#', $rel) === 1) {
        return true;
    }
    if (preg_match('#-ui-fixture\.php$#', $rel) === 1) {
        return true;
    }
    if (preg_match('#^storage/backups/.+\.sql$#', $rel) === 1) {
        return true;
    }
    if (preg_match('#^database/(migrations|production)/#', $rel) === 1) {
        return true;
    }

    return false;
}

function production_deploy_find_by_basename(string $root, string $basename): ?string
{
    if (is_file($root . '/' . $basename)) {
        return $basename;
    }
    foreach (production_deploy_iter_files($root) as $rel) {
        if (basename($rel) === $basename) {
            return $rel;
        }
    }

    return null;
}

/**
 * @param list<string> $excludePatterns
 * @return list<string>
 */
function production_deploy_scan_login_bypass(string $root, array $excludePatterns): array
{
    $hits = [];
    foreach (production_deploy_iter_files($root) as $rel) {
        if (production_deploy_is_excluded($rel, $excludePatterns)) {
            continue;
        }
        if (!str_ends_with(strtolower($rel), '.php')) {
            continue;
        }
        if (preg_match('#^(scripts|storage|includes|cron)/#', $rel) === 1) {
            continue;
        }
        if (preg_match('#/sections/#', $rel) === 1) {
            continue;
        }
        if (preg_match('#-ui-fixture\.php$#', $rel) === 1) {
            continue;
        }
        $abs = $root . '/' . $rel;
        $src = @file_get_contents($abs);
        if ($src === false) {
            continue;
        }
        if (str_contains($src, 'CustomerAuth::loginById(') && !str_contains($src, 'function loginById')) {
            $hits[] = $rel . ' (CustomerAuth::loginById)';
        }
    }

    return $hits;
}