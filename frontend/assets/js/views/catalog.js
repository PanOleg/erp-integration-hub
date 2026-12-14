/**
 * Склад і прайс: залишки по складах UA/PL (вільно / резерв), собівартість, маржа,
 * імпорт XML-прайсу постачальника зі звітом про зміни.
 */
import { api } from '../api.js';
import { esc, money, num, toast, withBusy, jsonBlock } from '../ui.js';

export async function render(root) {
  const [products, lastImport] = await Promise.all([api.get('/products'), api.get('/integrations/supplier/last-import')]);

  root.innerHTML = `
    <header class="page-head">
      <div>
        <h1>Склад і прайс</h1>
        <p>Два склади — Київ і Варшава. Резерв ставиться на склад у країні клієнта; якщо там не вистачає товару — на інший.
           Собівартість оновлюється з XML-прайсу постачальника в євро.</p>
      </div>
      <div class="page-head__actions">
        <a class="btn" href="/mock/supplier/price-list.xml" target="_blank" rel="noopener">Подивитися XML</a>
        <button type="button" class="btn btn--primary" id="import">Імпортувати прайс постачальника</button>
      </div>
    </header>
    <div id="report">${lastImport ? report(lastImport) : ''}</div>
    <div class="panel panel--flush table-wrap">
      <table class="table">
        <thead><tr><th>Товар</th><th>Склад Київ</th><th>Склад Варшава</th><th class="num">Собівартість</th><th class="num">Ціна</th><th class="num">Маржа</th><th class="num">У постачальника</th></tr></thead>
        <tbody>${products.map((p) => `<tr>
          <td><span class="mono">${esc(p.sku)}</span><br>${esc(p.name)}<br><span class="hint">${esc(p.brand)} · ${esc(p.category)}</span></td>
          <td>${stockBar(p.stock_ua, p.reserved_ua)}</td>
          <td>${stockBar(p.stock_pl, p.reserved_pl)}</td>
          <td class="num">${money(p.cost_price)}</td>
          <td class="num">${money(p.price)}</td>
          <td class="num ${p.margin_pct < 15 ? 'delta-up' : ''}">${num(p.margin_pct, 1)} %</td>
          <td class="num">${num(p.supplier_stock)}</td>
        </tr>`).join('')}</tbody>
      </table>
    </div>`;

  root.querySelector('#import').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
    const r = await api.post('/integrations/supplier/import');
    toast(`Імпорт: нових ${r.created}, оновлено ${r.updated}, пропущено ${r.skipped.length}`);
    await render(root);
  }));
}

function stockBar(qty, reserved) {
  const free = Math.max(0, qty - reserved);
  const total = Math.max(qty, 1);
  return `<div class="stockbar" title="Вільно ${free}, у резерві ${reserved}">
    <div class="stockbar__track"><span class="stockbar__free" style="width:${(free / total) * 100}%"></span><span class="stockbar__res" style="width:${(reserved / total) * 100}%"></span></div>
    <span class="stockbar__num">${free}${reserved ? ` + ${reserved} рез.` : ''}</span></div>`;
}

function report(r) {
  return `<section class="panel" style="margin-bottom:20px">
    <h2>Останній імпорт: ${esc(r.supplier)} · ${esc(r.imported_at)}</h2>
    <p class="muted" style="margin-top:-6px">Курс ${esc(r.currency)} ${r.rate} · нових ${r.created} · оновлено ${r.updated} · без змін ${r.unchanged} · пропущено ${r.skipped.length}</p>
    ${r.warnings.length ? `<div class="callout">${r.warnings.map((w) => `<div>⚠ ${esc(w)}</div>`).join('')}</div>` : ''}
    ${r.changes.length ? `<table class="table"><thead><tr><th>SKU</th><th>Товар</th><th class="num">Було</th><th class="num">Стало</th><th class="num">Зміна</th></tr></thead><tbody>
      ${r.changes.map((c) => `<tr><td class="mono">${esc(c.sku)}</td><td>${esc(c.name)}${c.type === 'created' ? ' <span class="tag tag--wh">новий</span>' : ''}</td>
        <td class="num">${c.old !== null ? money(c.old) : '—'}</td><td class="num">${money(c.new)}</td>
        <td class="num ${c.diff_pct > 0 ? 'delta-up' : 'delta-down'}">${c.diff_pct !== null ? `${c.diff_pct > 0 ? '+' : ''}${c.diff_pct} %` : ''}</td></tr>`).join('')}
      </tbody></table>` : ''}
    ${r.skipped.length ? `<details class="sql"><summary>Пропущені рядки (${r.skipped.length})</summary>${jsonBlock(r.skipped)}</details>` : ''}
  </section>`;
}
