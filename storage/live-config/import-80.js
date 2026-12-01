(async () => {
  const items = [{"name":"Colocasia Leaves (Arbi Patta)","unit":"kg","rate":32,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Drumstick Leaves","unit":"kg","rate":32,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Radish Leaves","unit":"kg","rate":32,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Beetroot Leaves","unit":"kg","rate":32,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Celery","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Basil","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Thai Basil","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Parsley","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Rosemary","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Thyme","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Oregano Leaves","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Lemongrass","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Chives","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Iceberg Lettuce","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Romaine Lettuce","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Green Leaf Lettuce","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Red Leaf Lettuce","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Kale","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Bok Choy","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Chinese Cabbage","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"}];
  const results = { offset: 80, limit: 20, created: 0, skipped: 0, errors: [] };
  for (const item of items) {
    const page = await fetch('https://veggietokri.com/admin/pricing/edit.php', {credentials:'include'});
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
    const res = await fetch('https://veggietokri.com/admin/pricing/edit.php', { method:'POST', body: fd, credentials:'include', redirect:'follow' });
    const body = await res.text();
    if (res.url.includes('edit.php?id=') || body.includes('Raw material saved')) {
      results.created++;
    } else if (/already exists/i.test(body)) {
      results.skipped++;
    } else {
      const err = body.match(/at-alert--error[^>]*>([\s\S]{0,180})/)?.[1]?.replace(/<[^>]+>/g,' ').trim();
      results.errors.push(item.name + ': ' + (err || 'failed'));
    }
  }
  const cnt = await fetch('https://veggietokri.com/admin/pricing/raw-materials.php?per_page=100', {credentials:'include'});
  const html = await cnt.text();
  results.totalRowsApprox = (html.match(/data-label="Name"/g) || []).length;
  return results;
})()