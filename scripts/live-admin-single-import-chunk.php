<?php

declare(strict_types=1);

$offset = (int) ($argv[1] ?? 0);
$limit = (int) ($argv[2] ?? 25);
$allPath = dirname(__DIR__) . '/storage/live-config/raw-materials-all.json';
$all = json_decode((string) file_get_contents($allPath), true, 512, JSON_THROW_ON_ERROR);
$slice = array_slice($all, $offset, $limit);
$json = json_encode($slice, JSON_UNESCAPED_UNICODE);
$editUrl = 'https://veggietokri.com/admin/pricing/edit.php';

echo <<<JS
(async () => {
  const items = {$json};
  const results = { offset: {$offset}, limit: {$limit}, created: 0, skipped: 0, errors: [] };
  for (const item of items) {
    const page = await fetch('{$editUrl}', {credentials:'include'});
    const doc = await page.text();
    const csrf = doc.match(/name="_csrf_token" value="([^"]+)"/)?.[1];
    if (!csrf) { results.errors.push('csrf missing'); break; }
    const fd = new FormData();
    fd.append('_csrf_token', csrf);
    fd.append('name', item.name);
    fd.append('code', '');
    fd.append('purchase_unit', item.unit);
    fd.append('purchase_rate', String(item.rate));
    fd.append('is_active', '1');
    const res = await fetch('{$editUrl}', { method:'POST', body: fd, credentials:'include', redirect:'follow' });
    const body = await res.text();
    if (res.url.includes('id=') || body.includes('Raw material saved')) {
      results.created++;
    } else if (/already exists/i.test(body)) {
      results.skipped++;
    } else {
      const err = body.match(/at-alert--error[^>]*>([\\s\\S]{0,180})/)?.[1]?.replace(/<[^>]+>/g,' ').trim();
      results.errors.push(item.name + ': ' + (err || 'failed'));
    }
  }
  const cnt = await fetch('https://veggietokri.com/admin/pricing/raw-materials.php?per_page=100', {credentials:'include'});
  const html = await cnt.text();
  results.totalRowsApprox = (html.match(/data-label="Name"/g) || []).length;
  return results;
})()
JS;