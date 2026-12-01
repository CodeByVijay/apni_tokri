(async () => {
  const items = [{"name":"Baby Potato","unit":"kg","rate":11,"confidence":"indicative","source":"AGMARK median potato scaled","source_date":"2026-12-01"},{"name":"White Onion","unit":"kg","rate":35,"confidence":"verified","source":"Sanwer F&V modal onion ₹3500\/qtl","source_date":"2026-11-30"},{"name":"Small Onion","unit":"kg","rate":38,"confidence":"indicative","source":"Sanwer onion modal + variety uplift","source_date":"2026-11-30"},{"name":"Cherry Tomato","unit":"kg","rate":22,"confidence":"indicative","source":"Tomato modal Indore + premium","source_date":"2026-12-01"},{"name":"Green Chilli (Hari Mirch)","unit":"kg","rate":45,"confidence":"indicative","source":"Regional wholesale Dec 2026","source_date":"2026-12-01"},{"name":"Fresh Red Chilli","unit":"kg","rate":55,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Ginger (Adrak)","unit":"kg","rate":140,"confidence":"indicative","source":"MP wholesale spice Dec 2026","source_date":"2026-12-01"},{"name":"Garlic (Lahsun)","unit":"kg","rate":40,"confidence":"verified","source":"ZS Commerce Indore APMC aggregate","source_date":"2026-12-01"},{"name":"Green Garlic","unit":"kg","rate":120,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Fresh Turmeric","unit":"kg","rate":90,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Brinjal (Baingan)","unit":"kg","rate":35,"confidence":"verified","source":"Sanwer F&V mandi listing Dec 2026","source_date":"2026-11-30"},{"name":"Small Brinjal","unit":"kg","rate":35,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Long Brinjal","unit":"kg","rate":32,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Cauliflower (Phool Gobhi)","unit":"kg","rate":38,"confidence":"indicative","source":"Indore F&V Dec 2026","source_date":"2026-12-01"},{"name":"Cabbage (Patta Gobhi)","unit":"kg","rate":22,"confidence":"indicative","source":"Indore F&V Dec 2026","source_date":"2026-12-01"},{"name":"Red Cabbage","unit":"kg","rate":65,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Red Carrot","unit":"kg","rate":35,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Orange Carrot","unit":"kg","rate":32,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"},{"name":"Green Peas (Matar)","unit":"kg","rate":62,"confidence":"indicative","source":"Seasonal MP Dec 2026","source_date":"2026-12-01"},{"name":"French Beans","unit":"kg","rate":45,"confidence":"indicative_dec2026","source":"Wholesale benchmark Dec 2026 — review in Purchase Rates","source_date":"2026-12-01"}];
  const results = { offset: 0, limit: 20, created: 0, skipped: 0, errors: [] };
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