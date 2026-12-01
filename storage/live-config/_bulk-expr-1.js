(async () => {
  const batch = [{"name":"Potato (Aloo)","unit":"kg","rate":9},{"name":"Baby Potato","unit":"kg","rate":15},{"name":"White Onion","unit":"kg","rate":52},{"name":"Small Onion","unit":"kg","rate":58},{"name":"Cherry Tomato","unit":"kg","rate":55},{"name":"Green Chilli (Hari Mirch)","unit":"kg","rate":45},{"name":"Fresh Red Chilli","unit":"kg","rate":55},{"name":"Ginger (Adrak)","unit":"kg","rate":180},{"name":"Garlic (Lahsun)","unit":"kg","rate":130},{"name":"Green Garlic","unit":"kg","rate":120},{"name":"Fresh Turmeric","unit":"kg","rate":90},{"name":"Brinjal (Baingan)","unit":"kg","rate":30},{"name":"Small Brinjal","unit":"kg","rate":35},{"name":"Long Brinjal","unit":"kg","rate":32},{"name":"Cauliflower (Phool Gobhi)","unit":"kg","rate":38},{"name":"Cabbage (Patta Gobhi)","unit":"kg","rate":22},{"name":"Red Cabbage","unit":"kg","rate":65},{"name":"Red Carrot","unit":"kg","rate":35},{"name":"Orange Carrot","unit":"kg","rate":32},{"name":"Green Peas (Matar)","unit":"kg","rate":62},{"name":"French Beans","unit":"kg","rate":45},{"name":"Cluster Beans (Gawar Phali)","unit":"kg","rate":40},{"name":"Broad Beans (Sem Phali)","unit":"kg","rate":42},{"name":"Long Beans (Barbati)","unit":"kg","rate":38},{"name":"Flat Beans","unit":"kg","rate":40},{"name":"Green Capsicum","unit":"kg","rate":55},{"name":"Red Capsicum","unit":"kg","rate":75},{"name":"Yellow Capsicum","unit":"kg","rate":80},{"name":"Cucumber (Kheera)","unit":"kg","rate":28},{"name":"Indian Cucumber (Kakdi)","unit":"kg","rate":25},{"name":"White Radish (Mooli)","unit":"kg","rate":22},{"name":"Red Radish","unit":"kg","rate":28},{"name":"Beetroot (Chukandar)","unit":"kg","rate":30},{"name":"Turnip (Shalgam)","unit":"kg","rate":28},{"name":"Sweet Potato (Shakarkand)","unit":"kg","rate":35},{"name":"Sweet Corn","unit":"kg","rate":35},{"name":"Baby Corn","unit":"kg","rate":55},{"name":"Spring Onion","unit":"kg","rate":45},{"name":"Raw Banana","unit":"kg","rate":28},{"name":"Raw Papaya","unit":"kg","rate":22},{"name":"Raw Mango","unit":"kg","rate":55},{"name":"Lemon","unit":"kg","rate":45},{"name":"Lime","unit":"kg","rate":50},{"name":"Bottle Gourd (Lauki)","unit":"kg","rate":22},{"name":"Bitter Gourd (Karela)","unit":"kg","rate":38},{"name":"Ridge Gourd (Turai)","unit":"kg","rate":28},{"name":"Sponge Gourd (Gilki)","unit":"kg","rate":25},{"name":"Round Gourd (Tinda)","unit":"kg","rate":32},{"name":"Pumpkin (Kaddu)","unit":"kg","rate":20},{"name":"Ash Gourd (Petha)","unit":"kg","rate":18}];
  const form = document.querySelector('form input[name="action"][value="bulk_add"]')?.closest('form');
  if (!form) return { ok: false, error: 'bulk form not found' };
  const csrf = form.querySelector('input[name="csrf_token"]')?.value;
  if (!csrf) return { ok: false, error: 'csrf missing' };
  const fd = new FormData();
  fd.append('csrf_token', csrf);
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