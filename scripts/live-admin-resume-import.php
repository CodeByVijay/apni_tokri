<?php

declare(strict_types=1);

$limit = (int) ($argv[1] ?? 25);
$allPath = dirname(__DIR__) . '/storage/live-config/raw-materials-all.json';
$all = json_decode((string) file_get_contents($allPath), true, 512, JSON_THROW_ON_ERROR);
$json = json_encode($all, JSON_UNESCAPED_UNICODE);
$editUrl = 'https://veggietokri.com/admin/pricing/edit.php';
$listUrl = 'https://veggietokri.com/admin/pricing/raw-materials.php';

echo <<<JS
(async () => {
  const items = {$json};
  const existing = new Set();
  const first = await fetch('{$listUrl}?per_page=100&page=1', {credentials:'include'});
  const firstHtml = await first.text();
  const totalMatch = firstHtml.match(/of (\\d+) raw materials/);
  const total = totalMatch ? parseInt(totalMatch[1], 10) : 0;
  const pages = Math.max(1, Math.ceil(total / 100));
  for (let page = 1; page <= pages; page++) {
    const html = page === 1 ? firstHtml : await (await fetch('{$listUrl}?per_page=100&page=' + page, {credentials:'include'})).text();
    const names = [...html.matchAll(/data-label="Name">([^<]+)/g)].map(m => m[1].trim().toLowerCase());
    names.forEach(n => existing.add(n));
  }
  const queue = items.filter(i => !existing.has(i.name.trim().toLowerCase())).slice(0, {$limit});
  const results = { existing: existing.size, queue: queue.length, created: 0, skipped: 0, errors: [] };
  for (const item of queue) {
    await new Promise(r => setTimeout(r, 150));
    const page = await fetch('{$editUrl}', {credentials:'include'});
    const doc = await page.text();
    const csrf = doc.match(/name="_csrf_token" value="([^"]+)"/)?.[1];
    if (!csrf) { results.errors.push('csrf'); break; }
    const fd = new FormData();
    fd.append('_csrf_token', csrf);
    fd.append('name', item.name);
    fd.append('code', '');
    fd.append('purchase_unit', item.unit);
    fd.append('purchase_rate', String(item.rate));
    fd.append('is_active', '1');
    const res = await fetch('{$editUrl}', { method:'POST', body: fd, credentials:'include', redirect:'follow' });
    const body = await res.text();
    if (res.url.includes('id=') || body.includes('Raw material saved')) results.created++;
    else if (/already exists/i.test(body)) results.skipped++;
    else results.errors.push(item.name);
  }
  results.remaining = items.length - existing.size - results.created;
  return results;
})()
JS;