<?php

declare(strict_types=1);

/** Emit JS to import rows via edit.php single-create (works when bulk_add routing not deployed). */

$allPath = dirname(__DIR__) . '/storage/live-config/raw-materials-all.json';
if (!is_readable($allPath)) {
    fwrite(STDERR, "Run emit-raw-material-batches.php first.\n");
    exit(1);
}
/** @var list<array{name:string,unit:string,rate:float}> $all */
$all = json_decode((string) file_get_contents($allPath), true, 512, JSON_THROW_ON_ERROR);
$json = json_encode($all, JSON_UNESCAPED_UNICODE);
$editUrl = 'https://veggietokri.com/admin/pricing/edit.php';

echo <<<JS
(async () => {
  const items = {$json};
  const existing = new Set();
  const probe = await fetch('https://veggietokri.com/admin/pricing/raw-materials.php?per_page=100', {credentials:'include'});
  const html = await probe.text();
  const rows = [...html.matchAll(/data-label="Name"[^>]*>\\s*([^<]+)/g)].map(m => m[1].trim().toLowerCase());
  rows.forEach(n => existing.add(n));
  const results = { created: 0, skipped: 0, errors: [] };
  for (const item of items) {
    const nk = item.name.trim().toLowerCase();
    if (existing.has(nk)) { results.skipped++; continue; }
    const page = await fetch('{$editUrl}', {credentials:'include'});
    const doc = await page.text();
    const csrf = doc.match(/name="_csrf_token" value="([^"]+)"/)?.[1];
    if (!csrf) { results.errors.push('csrf missing for ' + item.name); break; }
    const fd = new FormData();
    fd.append('_csrf_token', csrf);
    fd.append('name', item.name);
    fd.append('code', '');
    fd.append('purchase_unit', item.unit);
    fd.append('purchase_rate', String(item.rate));
    fd.append('is_active', '1');
    const res = await fetch('{$editUrl}', { method:'POST', body: fd, credentials:'include', redirect:'follow' });
    const body = await res.text();
    if (body.includes('Raw material saved') || res.url.includes('edit.php?id=')) {
      results.created++;
      existing.add(nk);
    } else if (body.includes('already exists')) {
      results.skipped++;
      existing.add(nk);
    } else {
      const err = body.match(/at-alert--error[^>]*>([\\s\\S]{0,200})/)?.[1]?.replace(/<[^>]+>/g,' ').trim();
      results.errors.push(item.name + ': ' + (err || 'save failed'));
      if (results.errors.length >= 5) break;
    }
  }
  return results;
})()
JS;