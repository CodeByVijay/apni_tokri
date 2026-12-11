<?php

declare(strict_types=1);

/**
 * Shared helpers for scripts/security/* audit and regression tests.
 */
final class SecurityAuditLib
{
  public static int $passed = 0;
  public static int $failed = 0;
  public static int $skipped = 0;

  public static function resetCounters(): void
  {
    self::$passed = 0;
    self::$failed = 0;
    self::$skipped = 0;
  }

  public static function ok(bool $condition, string $label): void
  {
    fwrite(STDOUT, ($condition ? 'OK' : 'FAIL') . ': ' . $label . PHP_EOL);
    if ($condition) {
      ++self::$passed;
    } else {
      ++self::$failed;
    }
  }

  public static function skip(string $label, string $reason = ''): void
  {
    $suffix = $reason !== '' ? ' (' . $reason . ')' : '';
    fwrite(STDOUT, 'SKIP: ' . $label . $suffix . PHP_EOL);
    ++self::$skipped;
  }

  public static function section(string $title): void
  {
    fwrite(STDOUT, PHP_EOL . '== ' . $title . ' ==' . PHP_EOL);
  }

  /** @return list<string> */
  public static function phpFilesUnder(string $root, array $relativeDirs): array
  {
    $files = [];
    foreach ($relativeDirs as $dir) {
      $path = rtrim($root, '/') . '/' . trim($dir, '/');
      if (!is_dir($path)) {
        continue;
      }
      $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
      );
      foreach ($it as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
          continue;
        }
        $files[] = $file->getPathname();
      }
    }
    sort($files);

    return $files;
  }

  /**
   * @param list<string> $patterns Regex patterns (one capture group for line number optional)
   * @return list<array{file: string, line: int, snippet: string}>
   */
  public static function grepFiles(array $files, array $patterns): array
  {
    $hits = [];
    foreach ($files as $file) {
      $lines = @file($file, FILE_IGNORE_NEW_LINES);
      if (!is_array($lines)) {
        continue;
      }
      foreach ($lines as $i => $line) {
        foreach ($patterns as $pattern) {
          if (preg_match($pattern, $line) === 1) {
            $hits[] = [
              'file' => $file,
              'line' => $i + 1,
              'snippet' => trim($line),
            ];
            break;
          }
        }
      }
    }

    return $hits;
  }

  public static function exitCode(): int
  {
    return self::$failed > 0 ? 1 : 0;
  }

  /** @return array{passed: int, failed: int, skipped: int} */
  public static function summary(): array
  {
    return [
      'passed' => self::$passed,
      'failed' => self::$failed,
      'skipped' => self::$skipped,
    ];
  }

  public static function printSummary(string $suiteName): void
  {
    $s = self::summary();
    fwrite(STDOUT, PHP_EOL . sprintf(
      '%s: %d passed, %d failed, %d skipped' . PHP_EOL,
      $suiteName,
      $s['passed'],
      $s['failed'],
      $s['skipped']
    ));
  }

  public static function requireCli(): void
  {
    if (PHP_SAPI !== 'cli') {
      fwrite(STDERR, "This script must run via CLI.\n");
      exit(2);
    }
  }

  public static function root(): string
  {
    return dirname(__DIR__, 3);
  }
}