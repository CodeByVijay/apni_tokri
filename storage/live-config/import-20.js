(async () => {
  const items = [{"name":"Cluster Beans (Gawar Phali)","unit":"kg","rate":40,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Broad Beans (Sem Phali)","unit":"kg","rate":42,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Long Beans (Barbati)","unit":"kg","rate":38,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Flat Beans","unit":"kg","rate":40,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Green Capsicum","unit":"kg","rate":55,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Red Capsicum","unit":"kg","rate":75,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Yellow Capsicum","unit":"kg","rate":80,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Cucumber (Kheera)","unit":"kg","rate":28,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Indian Cucumber (Kakdi)","unit":"kg","rate":25,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"White Radish (Mooli)","unit":"kg","rate":22,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Red Radish","unit":"kg","rate":28,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Beetroot (Chukandar)","unit":"kg","rate":30,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Turnip (Shalgam)","unit":"kg","rate":28,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Sweet Potato (Shakarkand)","unit":"kg","rate":35,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Sweet Corn","unit":"kg","rate":35,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Baby Corn","unit":"kg","rate":55,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Spring Onion","unit":"kg","rate":45,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Raw Banana","unit":"kg","rate":28,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Raw Papaya","unit":"kg","rate":22,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Raw Mango","unit":"kg","rate":55,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"}];
  const results = { offset: 20, limit: 20, created: 0, skipped: 0, errors: [] };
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