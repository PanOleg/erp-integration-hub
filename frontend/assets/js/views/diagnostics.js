/**
 * Діагностика: SQL-перевірки цілісності даних для розбору інцидентів L2/L3.
 * Показує SQL як є, пояснює наслідок і як прибрати першопричину.
 */
import { api } from '../api.js';
import { esc, toast, withBusy } from '../ui.js';

const SEVERITY = { critical: 'критично', warning: 'увага', info: 'інфо' };

export async function render(root) {
  const checks = await api.get('/diagnostics');
  const problems = checks.filter((c) => !c.ok).length;

  root.innerHTML = `
    <header class="page-head">
      <div>
        <h1>Діагностика</h1>
        <p>${problems ? `Знайдено проблем: ${problems} із ${checks.length}.` : 'Усі перевірки пройдено.'}
           Кожна перевірка — звичайний SQL-запит, який можна виконати в Adminer (порт 8089).</p>
      </div>
      <div class="page-head__actions"><button type="button" class="btn" id="rerun">Перевірити ще раз</button></div>
    </header>
    <div class="panel panel--flush">${checks.map(check).join('')}</div>`;

  root.querySelector('#rerun').addEventListener('click', (e) => withBusy(e.currentTarget, () => render(root)));
  root.querySelectorAll('[data-recalc]').forEach((b) => b.addEventListener('click', () => withBusy(b, async () => {
    const res = await api.post(`/orders/${b.dataset.recalc}/recalculate`);
    toast(`Перераховано: ${Object.keys(res.changed).join(', ') || 'без змін'}`);
    render(root);
  })));
  root.querySelectorAll('[data-retry]').forEach((b) => b.addEventListener('click', () => withBusy(b, async () => {
    await api.post(`/integrations/outbox/${b.dataset.retry}/retry`);
    toast('Задачу повернуто в чергу. Якщо причину не усунено, вона знову стане dead.');
    render(root);
  })));
}

function check(c) {
  const cls = c.ok ? 'is-ok' : `is-${c.severity}`;
  return `<article class="check">
    <span class="check__mark ${cls}" aria-hidden="true">${c.ok ? '✓' : '!'}</span>
    <div>
      <h3 style="margin:2px 0 4px">${esc(c.title)} ${c.ok ? '' : `<span class="res res--${c.severity === 'critical' ? 'error' : 'retry'}">${SEVERITY[c.severity]} · ${c.count}</span>`}</h3>
      <div class="muted" style="font-size:var(--fs-sm)">${esc(c.explain)}</div>
      ${c.ok ? '' : `<div class="check__fix"><strong>Як усунути причину:</strong> ${esc(c.fix)}</div>${rowsTable(c)}`}
      <details class="sql"><summary>SQL-запит</summary><pre class="code">${esc(c.sql)}</pre></details>
    </div>
  </article>`;
}

function rowsTable(c) {
  const cols = Object.keys(c.rows[0] || {});
  const action = (row) => {
    if (c.code === 'totals_mismatch') return `<button type="button" class="btn btn--sm" data-recalc="${row.id}">Перерахувати</button>`;
    if (c.code === 'dead_jobs') return `<button type="button" class="btn btn--sm" data-retry="${row.id}">Повторити</button>`;
    if (row.number && row.id) return `<a href="#/orders?open=${row.id}">Відкрити</a>`;
    return '';
  };
  return `<div class="table-wrap" style="margin-top:10px"><table class="table">
    <thead><tr>${cols.map((k) => `<th>${esc(k)}</th>`).join('')}<th></th></tr></thead>
    <tbody>${c.rows.map((r) => `<tr>${cols.map((k) => `<td class="${k.includes('id') || k === 'number' ? 'mono' : ''}">${esc(r[k])}</td>`).join('')}<td>${action(r)}</td></tr>`).join('')}</tbody>
  </table></div>`;
}
