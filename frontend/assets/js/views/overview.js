/**
 * Огляд: маршрут замовлень по статусах, KPI, продажі за 14 днів,
 * здоров'я інтеграцій і кнопки «спробувати» (симуляція вебхуків магазину).
 */
import { api } from '../api.js';
import { esc, money, num, jsonBlock, result, time, withBusy, toast } from '../ui.js';

const SCENARIOS = [
  ['normal', 'Нове замовлення з сайту', 'Підписаний вебхук → замовлення → автоматизації'],
  ['duplicate', 'Повторна доставка вебхука', 'Та сама подія двічі: друга відхиляється як дубль'],
  ['invalid', 'Невалідні дані', 'Неіснуючий SKU, кількість 0, поганий email → 422'],
  ['bad_signature', 'Чужий підпис', 'HMAC не збігається → 401, замовлення не створюється'],
  ['b2b_no_phone', 'B2B без телефону', 'Пройде в ERP, але перевізник відхилить ТТН'],
];

export async function render(root) {
  const d = await api.get('/dashboard');

  root.innerHTML = `
    <header class="page-head">
      <div>
        <h1>Огляд</h1>
        <p>Замовлення з сайту, маркетплейсу та від менеджерів проходять статусну модель. Тригери на кожному кроці
           резервують товар, формують документи та викликають зовнішні системи.</p>
      </div>
    </header>

    <section class="panel" aria-label="Замовлення за статусами">
      <h2>Де зараз замовлення</h2>
      <div class="route" style="--stops:${d.funnel.length}">
        ${d.funnel.map((s) => `
          <a class="route__stop ${['delivered', 'cancelled'].includes(s.code) ? 'is-final' : ''}" href="#/orders?status=${esc(s.code)}" style="--c:${esc(s.color)}">
            <span class="route__dot">${s.cnt}</span>
            <span class="route__name">${esc(s.name)}</span>
          </a>`).join('')}
      </div>
      <div class="kpis">
        ${kpi(money(d.kpi.revenue_30d), 'виручка за 30 днів')}
        ${kpi(num(d.kpi.orders_today), 'замовлень сьогодні')}
        ${kpi(money(d.kpi.avg_check), 'середній чек')}
        ${kpi(`${num(d.kpi.margin_pct, 1)} %`, `маржа, ${money(d.kpi.margin_30d)}`)}
      </div>
    </section>

    <div class="grid-2">
      <section class="panel">
        <h2>Продажі за 14 днів</h2>
        ${chart(d.series)}
      </section>
      <section class="panel">
        <h2>Інтеграції за добу</h2>
        ${integrationsTable(d.integrations)}
        <p class="hint" style="margin:12px 0 0">Черга задач: ${Object.entries(d.outbox).map(([k, v]) => `${result(k)} ${v}`).join(' ') || 'порожня'}</p>
      </section>
    </div>

    <section class="panel" style="margin-top:20px">
      <h2>Спробуйте: інтернет-магазин надсилає вебхук</h2>
      <p class="hint" style="margin-top:-6px">Справжній HTTP-запит з підписом HMAC-SHA256 на <code>/api/webhooks/shop/orders</code>.</p>
      <div class="try">
        ${SCENARIOS.map(([mode, title, desc]) => `<button type="button" data-mode="${mode}"><strong>${esc(title)}</strong><span>${esc(desc)}</span></button>`).join('')}
      </div>
      <div class="result" id="sim-result"></div>
    </section>

    <div class="grid-2">
      <section class="panel panel--flush">
        <h2 style="padding:18px 20px 4px">Останні спрацювання правил</h2>
        <table class="table">
          <tbody>
            ${d.recent_automation.map((r) => `
              <tr class="is-clickable" data-order="${r.order_id}">
                <td class="mono">${esc(time(r.created_at))}</td>
                <td>${esc(r.rule_name)}</td>
                <td class="mono">${esc(r.order_number || '')}</td>
                <td>${result(r.result)}</td>
              </tr>`).join('') || '<tr><td class="empty">Правила ще не спрацьовували</td></tr>'}
          </tbody>
        </table>
      </section>
      <section class="panel panel--flush">
        <h2 style="padding:18px 20px 4px">Топ товарів</h2>
        <table class="table">
          <tbody>
            ${d.top_products.map((p) => `
              <tr><td><span class="mono">${esc(p.sku)}</span><br><span class="hint">${esc(p.name)}</span></td>
                  <td class="num">${num(p.qty)} шт.</td><td class="num">${money(p.revenue)}</td></tr>`).join('')}
          </tbody>
        </table>
      </section>
    </div>`;

  root.querySelectorAll('[data-mode]').forEach((btn) =>
    btn.addEventListener('click', () => withBusy(btn, () => simulate(btn.dataset.mode, root))),
  );
  root.querySelectorAll('[data-order]').forEach((tr) =>
    tr.addEventListener('click', () => { location.hash = `#/orders?open=${tr.dataset.order}`; }),
  );
}

async function simulate(mode, root) {
  const res = await api.post('/simulate/shop-order', { mode });
  const box = root.querySelector('#sim-result');
  const created = res.responses.find((r) => r.body?.order_id);

  box.innerHTML = `
    <div class="grid-2" style="margin-top:0">
      <div><h3>Що надіслав магазин <span class="hint mono">X-Event-Id: ${esc(res.event_id)}</span></h3>${jsonBlock(res.payload)}</div>
      <div>
        <h3>Що відповіла ERP</h3>
        ${res.responses.map((r, i) => `<p class="hint" style="margin:6px 0">Спроба ${i + 1}: HTTP ${r.http_status}</p>${jsonBlock(r.body)}`).join('')}
        ${created ? `<p><a href="#/orders?open=${created.body.order_id}">Відкрити ${esc(created.body.number)}</a> — подивіться, які правила спрацювали.</p>` : ''}
      </div>
    </div>`;
  toast(created ? `Створено ${created.body.number}` : `HTTP ${res.responses[0].http_status}`, created ? 'ok' : 'bad');
}

const kpi = (value, label) => `<div class="kpi"><div class="kpi__value">${value}</div><div class="kpi__label">${esc(label)}</div></div>`;

function chart(series) {
  const w = 560, h = 190, pad = 22;
  const max = Math.max(1, ...series.map((s) => s.revenue));
  const bw = (w - pad) / series.length;
  const today = series[series.length - 1]?.day;

  const bars = series.map((s, i) => {
    const bh = Math.max(2, (s.revenue / max) * (h - pad * 2));
    const x = pad + i * bw + 3;
    const label = new Date(s.day).getDate();
    return `<g><title>${s.day}: ${money(s.revenue)}, ${s.orders} замовл.</title>
      <rect class="bar ${s.day === today ? 'is-today' : ''}" x="${x}" y="${h - pad - bh}" width="${bw - 6}" height="${bh}" rx="3"/>
      <text x="${x + (bw - 6) / 2}" y="${h - 6}" text-anchor="middle">${label}</text></g>`;
  }).join('');

  return `<svg class="chart" viewBox="0 0 ${w} ${h}" role="img" aria-label="Виручка по днях">
    <text x="0" y="12">${money(max)}</text>${bars}</svg>`;
}

function integrationsTable(rows) {
  if (!rows.length) return '<p class="empty">За добу обміну не було.</p>';
  const names = { shop: 'Інтернет-магазин', carrier: 'Служба доставки', supplier: 'Постачальник (XML)', email: 'Email' };
  return `<table class="table"><thead><tr><th>Система</th><th class="num">Викликів</th><th class="num">Помилок</th><th class="num">Сер. час</th></tr></thead><tbody>
    ${rows.map((r) => `<tr class="is-clickable" onclick="location.hash='#/integrations?system=${esc(r.system)}'">
      <td>${esc(names[r.system] || r.system)}</td><td class="num">${r.total}</td>
      <td class="num">${r.errors ? `<span class="res res--error">${r.errors}</span>` : 0}</td><td class="num">${r.avg_ms} мс</td></tr>`).join('')}
    </tbody></table>`;
}
