(async () => {
  const items = [{"name":"Lemon","unit":"kg","rate":45,"confidence":"indicative","source":"Indore fruit Dec 2026","source_date":"2026-12-01"},{"name":"Lime","unit":"kg","rate":50,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Bottle Gourd (Lauki)","unit":"kg","rate":22,"confidence":"verified","source":"Sanwer F&V mandi","source_date":"2026-11-30"},{"name":"Bitter Gourd (Karela)","unit":"kg","rate":40,"confidence":"indicative","source":"Sanwer regional modal Dec 2026","source_date":"2026-11-30"},{"name":"Ridge Gourd (Turai)","unit":"kg","rate":30,"confidence":"indicative","source":"Gourd basket MP Dec 2026","source_date":"2026-12-01"},{"name":"Sponge Gourd (Gilki)","unit":"kg","rate":40,"confidence":"verified","source":"Sanwer modal ₹4000\/qtl","source_date":"2026-11-30"},{"name":"Round Gourd (Tinda)","unit":"kg","rate":32,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Pumpkin (Kaddu)","unit":"kg","rate":20,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Ash Gourd (Petha)","unit":"kg","rate":18,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Pointed Gourd (Parwal)","unit":"kg","rate":45,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Ivy Gourd (Kundru)","unit":"kg","rate":40,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Snake Gourd","unit":"kg","rate":35,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Drumstick (Sahjan)","unit":"kg","rate":55,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Raw Jackfruit (Kathal)","unit":"kg","rate":45,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Colocasia (Arbi)","unit":"kg","rate":40,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Elephant Foot Yam (Suran)","unit":"kg","rate":35,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Purple Yam (Ratalu)","unit":"kg","rate":38,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Lotus Stem (Kamal Kakdi)","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Indian Gooseberry (Amla)","unit":"kg","rate":55,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Green Chickpeas (Hara Chana)","unit":"kg","rate":55,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"}];
  const results = { offset: 40, limit: 20, created: 0, skipped: 0, errors: [] };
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