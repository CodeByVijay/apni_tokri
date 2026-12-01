(async () => {
  const items = [{"name":"Arugula","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Broccoli","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Green Zucchini","unit":"kg","rate":65,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Yellow Zucchini","unit":"kg","rate":70,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Button Mushroom","unit":"kg","rate":140,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Oyster Mushroom","unit":"kg","rate":160,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Shiitake Mushroom","unit":"kg","rate":450,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Asparagus","unit":"kg","rate":280,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Leek","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Brussels Sprouts","unit":"kg","rate":180,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Snow Peas","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Sugar Snap Peas","unit":"kg","rate":130,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Jalapeno","unit":"kg","rate":95,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Avocado","unit":"kg","rate":180,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Bell Pepper Mix","unit":"kg","rate":75,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Microgreens","unit":"kg","rate":180,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Bean Sprouts","unit":"kg","rate":45,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Apple","unit":"kg","rate":120,"confidence":"indicative","source":"Wholesale fruit Dec 2026","source_date":"2026-12-01"},{"name":"Green Apple","unit":"kg","rate":130,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Banana","unit":"kg","rate":38,"confidence":"indicative","source":"Indore fruit Dec 2026","source_date":"2026-12-01"}];
  const results = { offset: 100, limit: 20, created: 0, skipped: 0, errors: [] };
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