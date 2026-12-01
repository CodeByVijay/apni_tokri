<?php

declare(strict_types=1);

$batchNum = (int) ($argv[1] ?? 0);
if ($batchNum < 1) {
    fwrite(STDERR, "Usage: php live-admin-bulk-post-expression.php <batch 1..N>\n");
    exit(1);
}
$path = dirname(__DIR__) . '/storage/live-config/raw-materials-batch-' . $batchNum . '.json';
if (!is_readable($path)) {
    fwrite(STDERR, "Missing {$path}\n");
    exit(1);
}
$batch = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$json = json_encode($batch, JSON_UNESCAPED_UNICODE);

echo <<<JS
(async () => {
  const batch = {$json};
  const form = document.querySelector('form input[name="action"][value="bulk_add"]')?.closest('form');
  if (!form) return { ok: false, error: 'bulk form not found' };
  const csrf = form.querySelector('input[name="_csrf_token"]')?.value;
  if (!csrf) return { ok: false, error: 'csrf missing' };
  const fd = new FormData();
  fd.append('_csrf_token', csrf);
  fd.append('action', 'bulk_add');
  for (const row of batch) {
    fd.append('bulk_name[]', row.name);
    fd.append('bulk_unit[]', row.unit);
    fd.append('bulk_rate[]', String(row.rate));
  }
  const res = await fetch(form.getAttribute('action') || location.href.split('?')[0], {
    method: 'POST',
    body: fd,
    credentials: 'same-origin',
    redirect: 'follow',
  });
  const text = await res.text();
  const flash = text.match(/class="at-alert[^"]*at-alert--success[^"]*"[^>]*>([^<]+)/);
  const err = text.match(/class="at-alert[^"]*at-alert--error[^"]*"[^>]*>([^<]+)/);
  const count = (text.match(/data-at-bulk-row/g) || []).length;
  const rows = document.querySelectorAll('table.at-admin-table tbody tr').length;
  return {
    ok: !err,
    status: res.status,
    url: res.url,
    flash: flash ? flash[1].trim() : null,
    err: err ? err[1].trim().slice(0, 500) : null,
    tbodyRowsAfterNav: rows,
    pageHasSuccess: text.includes('ingredient') && text.includes('added'),
  };
})()
JS;