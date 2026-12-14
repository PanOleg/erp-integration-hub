/**
 * Замовлення: канбан за статусами + картка замовлення в шухляді
 * (маршрут статусів, переходи, позиції, розраховувані й кастомні поля,
 * хронологія з каскадом автоматизацій, документи, інтеграції).
 */
import { api } from '../api.js';
import {
  esc, money, num, dateTime, dict, statusPill, result, jsonBlock, toast, withBusy,
  openDrawer, drawerBody, tabs, bindTabs, PAYMENT, SOURCE, loading,
} from '../ui.js';

/** Основний шлях замовлення для «маршруту» в картці. */
const MAIN_PATH = ['new', 'confirmed', 'paid', 'assembling', 'shipped', 'delivered'];

let rootEl = null;

export async function render(root, params) {
  rootEl = root;
  root.innerHTML = `
    <header class="page-head">
      <div>
        <h1>Замовлення</h1>
        <p>Колонки — статуси зі статусної моделі. Відкрийте замовлення, щоб змінити статус і подивитися, які правила спрацювали.</p>
      </div>
    </header>
    <div class="toolbar">
      <input class="input" type="search" id="q" placeholder="Номер, клієнт, телефон, ID магазину" value="${esc(params.get('q') || '')}" aria-label="Пошук">
      <select class="select" id="source" aria-label="Джерело">
        <option value="">Усі джерела</option>
        ${Object.entries(SOURCE).map(([k, v]) => `<option value="${k}">${v}</option>`).join('')}
      </select>
      <span class="hint" id="count"></span>
    </div>
    <div class="board" id="board">${loading()}</div>`;

  const reload = () => loadBoard(root, params.get('status'));
  let timer;
  root.querySelector('#q').addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(reload, 250); });
  root.querySelector('#source').addEventListener('change', reload);
  await reload();

  if (params.get('open')) openOrder(Number(params.get('open')));
}

const FINAL_LIMIT = 8;

async function loadBoard(root, onlyStatus) {
  const q = root.querySelector('#q').value.trim();
  const source = root.querySelector('#source').value;
  const orders = await api.get(`/orders?${new URLSearchParams({ q, source })}`);
  if (!root.querySelector('#board')) return; // користувач уже перейшов на інший розділ
  root.querySelector('#count').textContent = `${orders.length} замовлень`;

  const statuses = onlyStatus ? dict.statuses.filter((s) => s.code === onlyStatus) : dict.statuses;
  root.querySelector('#board').innerHTML = statuses.map((s) => {
    const list = orders.filter((o) => o.status === s.code);
    // Фінальні колонки за два місяці довгі: на загальній дошці — лише останні, решта за посиланням.
    const shown = !onlyStatus && s.is_final && list.length > FINAL_LIMIT ? list.slice(0, FINAL_LIMIT) : list;
    const more = list.length - shown.length;
    return `<section class="col" style="--c:${esc(s.color)}" aria-label="${esc(s.name)}">
      <div class="col__head"><h2>${esc(s.name)}</h2><span class="col__count">${list.length}</span></div>
      <div class="col__list">${shown.map(card).join('') || '<div class="empty">Порожньо</div>'}
        ${more ? `<a class="col__more" href="#/orders?status=${esc(s.code)}">Ще ${more} — показати всі</a>` : ''}</div>
    </section>`;
  }).join('') + (onlyStatus ? `<p><a href="#/orders">Показати всі статуси</a></p>` : '');

  root.querySelectorAll('[data-open]').forEach((b) => b.addEventListener('click', () => openOrder(Number(b.dataset.open))));
}

function card(o) {
  return `<button type="button" class="ocard" data-open="${o.id}">
    <div class="ocard__top"><span class="ocard__num">${esc(o.number)}</span><span class="ocard__sum">${money(o.total)}</span></div>
    <div class="ocard__who">${esc(o.customer_name)}</div>
    <div class="ocard__tags">
      ${o.priority === 'VIP' ? '<span class="tag tag--vip">VIP</span>' : ''}
      <span class="tag">${esc(PAYMENT[o.payment_method])}</span>
      ${o.warehouse_code ? `<span class="tag tag--wh">${esc(o.warehouse_code)}</span>` : ''}
      ${o.ttn ? `<span class="tag tag--ttn">${esc(o.ttn)}</span>` : ''}
    </div>
  </button>`;
}

// ============================================================ Картка замовлення

let currentTab = 'details';

export async function openOrder(id) {
  openDrawer(loading(), () => rootEl?.querySelector('#board') && loadBoard(rootEl, null));
  await renderOrder(id);
}

async function renderOrder(id) {
  const o = await api.get(`/orders/${id}`);
  const body = drawerBody();

  body.innerHTML = `
    <h1 id="drawer-title"><code>${esc(o.number)}</code> ${statusPill(o.status)}</h1>
    <p class="muted" style="margin:6px 0 0">${esc(o.customer.name)} · ${esc(SOURCE[o.source] || o.source)}${o.external_id ? ` · <span class="mono">${esc(o.external_id)}</span>` : ''} · ${dateTime(o.created_at)}</p>
    ${track(o.status, o.payment_method)}
    <div class="toolbar" style="margin:14px 0 0">
      ${o.allowed_next.map((code) => `<button type="button" class="btn ${code === 'cancelled' ? 'btn--danger' : 'btn--primary'}" data-status="${code}">
        ${code === 'cancelled' ? 'Скасувати' : `Перевести в «${esc(dict.statusMap[code]?.name || code)}»`}</button>`).join('')
        || '<span class="hint">Фінальний статус — переходів немає.</span>'}
    </div>
    ${tabs([
      ['details', 'Деталі'],
      ['timeline', `Хронологія (${o.timeline.length})`],
      ['documents', `Документи (${o.documents.length})`],
      ['integrations', `Інтеграції (${o.integration_logs.length})`],
    ], currentTab)}
    <div id="tab-body"></div>`;

  const show = (tab) => { currentTab = tab; body.querySelector('#tab-body').innerHTML = TAB_RENDERERS[tab](o); bindTab(tab, o); };
  bindTabs(body, show);
  show(currentTab);

  body.querySelectorAll('[data-status]').forEach((btn) =>
    btn.addEventListener('click', () => withBusy(btn, async () => {
      const res = await api.post(`/orders/${o.id}/status`, { status: btn.dataset.status });
      toast(`Статус: ${dict.statusMap[res.order.status]?.name}. Перевірте хронологію — там видно спрацювання правил.`);
      currentTab = 'timeline';
      await renderOrder(o.id);
    })),
  );
}

function track(status, paymentMethod) {
  // Накладений платіж не проходить «Оплачено» — оплата при отриманні.
  const main = paymentMethod === 'cod' ? MAIN_PATH.filter((s) => s !== 'paid') : MAIN_PATH;
  const path = status === 'cancelled' ? ['new', 'cancelled'] : main;
  const idx = path.indexOf(status);
  return `<div class="track" aria-label="Маршрут замовлення">${path.map((code, i) => {
    const s = dict.statusMap[code];
    const state = i < idx ? 'is-done' : i === idx ? 'is-current' : '';
    return `${i ? `<span class="track__bar ${i <= idx ? 'is-done' : ''}"></span>` : ''}<span class="track__step ${state}" style="--c:${esc(s.color)}">${esc(s.name)}</span>`;
  }).join('')}</div>`;
}

const TAB_RENDERERS = {
  details: (o) => `
    <h3>Розраховувані поля <span class="hint">(ƒ — рахує OrderCalculator з позицій)</span></h3>
    <dl class="facts">
      ${fact('Сума товарів', money(o.subtotal), true)}
      ${fact('Знижка', money(o.discount))}
      ${fact('До сплати', money(o.total), true)}
      ${fact('Собівартість', money(o.cost_total), true)}
      ${fact('Маржа', `${money(o.margin)} · ${num(o.margin_pct, 1)} %`, true)}
      ${fact('Вага', `${num(o.weight_kg, 1)} кг`, true)}
      ${fact('Склад', o.warehouse ? `${o.warehouse.code} · ${o.warehouse.city}` : 'не зарезервовано')}
      ${fact('Оплата', `${PAYMENT[o.payment_method]} · ${o.payment_status === 'paid' ? 'оплачено' : 'очікується'}`)}
    </dl>
    <div class="toolbar" style="margin:10px 0 0"><button type="button" class="btn btn--sm" id="recalc">Перерахувати суми</button></div>

    <div class="panel panel--flush" style="margin-top:18px">
      <table class="table">
        <thead><tr><th>Артикул</th><th>Товар</th><th class="num">К-сть</th><th class="num">Ціна</th><th class="num">Сума</th></tr></thead>
        <tbody>${o.items.map((i) => `<tr><td class="mono">${esc(i.sku)}</td><td>${esc(i.name)}</td><td class="num">${i.qty}</td>
          <td class="num">${money(i.price)}</td><td class="num">${money(i.line_total)}</td></tr>`).join('')}</tbody>
      </table>
    </div>

    <h3 style="margin-top:22px">Кастомні поля</h3>
    <form class="cf-grid" id="cf-form">
      ${dict.customFields.filter((f) => f.entity === 'order').map((f) => cfInput(f, o.cf[f.code])).join('')}
    </form>
    <div class="toolbar" style="margin-top:10px"><button type="button" class="btn btn--sm btn--primary" id="cf-save">Зберегти поля</button></div>

    <h3 style="margin-top:22px">Клієнт</h3>
    <dl class="facts">
      ${fact('Ім\'я', esc(o.customer.name))}
      ${fact('Телефон', o.customer.phone ? `<span class="mono">${esc(o.customer.phone)}</span>` : '<span class="res res--error">немає</span>')}
      ${fact('Email', esc(o.customer.email || '—'))}
      ${fact('Тип / країна', `${o.customer.type.toUpperCase()} · ${esc(o.customer.country)}`)}
      ${fact('Доставка', esc(`${o.delivery_city}, ${o.delivery_address}`))}
    </dl>`,

  timeline: (o) => `
    <p class="hint">Бурштинові вузли — спрацювання правил. Відступ показує глибину каскаду: правило змінило статус → це запустило наступні правила.</p>
    <ol class="timeline">${o.timeline.map(timelineItem).join('')}</ol>`,

  documents: (o) => `
    <div class="toolbar">
      <button type="button" class="btn" data-gen="invoice">Сформувати рахунок</button>
      <button type="button" class="btn" data-gen="packing_list">Сформувати пакувальний лист</button>
    </div>
    <div class="panel panel--flush">
      <table class="table"><tbody>
        ${o.documents.map((d) => `<tr class="is-clickable" data-doc="${d.id}">
          <td>${d.kind === 'email' ? '✉' : '🖨'}</td><td>${esc(d.title)}</td><td class="hint">${dateTime(d.created_at)}</td>
          <td class="num"><a href="${api.documentUrl(d.id)}" target="_blank" rel="noopener">Відкрити</a></td></tr>`).join('')
          || '<tr><td class="empty">Документів ще немає. Їх формують правила або кнопки вище.</td></tr>'}
      </tbody></table>
    </div>`,

  integrations: (o) => `
    <h3>Задачі в черзі outbox</h3>
    <div class="panel panel--flush">
      <table class="table"><tbody>
        ${o.jobs.map((j) => `<tr><td class="mono">#${j.id}</td><td class="mono">${esc(j.type)}</td><td>${result(j.status)}</td>
          <td class="num">${j.attempts}/${j.max_attempts}</td>
          <td>${j.last_error ? `<span class="hint">${esc(j.last_error)}</span>` : ''}</td>
          <td>${['dead', 'retry'].includes(j.status) ? `<button type="button" class="btn btn--sm" data-retry="${j.id}">Повторити</button>` : ''}</td></tr>`).join('')
          || '<tr><td class="empty">Задач немає</td></tr>'}
      </tbody></table>
    </div>
    <h3 style="margin-top:20px">Журнал обміну</h3>
    <div class="panel panel--flush">
      <table class="table"><tbody>
        ${o.integration_logs.map((l) => `<tr class="is-clickable" data-log="${l.id}">
          <td>${l.direction === 'in' ? '⬇' : '⬆'}</td><td>${esc(l.system)}</td><td class="mono">${esc(l.operation)}</td>
          <td class="num">${l.response_code ?? '—'}</td><td>${result(l.status)}</td><td class="hint">${dateTime(l.created_at)}</td></tr>`).join('')
          || '<tr><td class="empty">Обміну з зовнішніми системами ще не було</td></tr>'}
      </tbody></table>
    </div>
    <div id="log-detail" style="margin-top:16px"></div>`,
};

function bindTab(tab, o) {
  const body = drawerBody();
  if (tab === 'details') {
    body.querySelector('#recalc').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
      const res = await api.post(`/orders/${o.id}/recalculate`);
      const changed = Object.entries(res.changed);
      toast(changed.length ? `Виправлено: ${changed.map(([k, v]) => `${k} ${v.before} → ${v.after}`).join(', ')}` : 'Суми вже коректні');
      renderOrder(o.id);
    }));
    body.querySelector('#cf-save').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
      const fields = Object.fromEntries(new FormData(body.querySelector('#cf-form')));
      body.querySelectorAll('#cf-form input[type=checkbox]').forEach((c) => { fields[c.name] = c.checked ? '1' : '0'; });
      await api.put(`/orders/${o.id}`, { custom_fields: fields });
      toast('Кастомні поля збережено');
    }));
  }
  if (tab === 'documents') {
    body.querySelectorAll('[data-gen]').forEach((b) => b.addEventListener('click', () => withBusy(b, async () => {
      const doc = await api.post(`/orders/${o.id}/documents/${b.dataset.gen}`);
      window.open(api.documentUrl(doc.id), '_blank', 'noopener');
      renderOrder(o.id);
    })));
  }
  if (tab === 'integrations') {
    body.querySelectorAll('[data-retry]').forEach((b) => b.addEventListener('click', () => withBusy(b, async () => {
      await api.post(`/integrations/outbox/${b.dataset.retry}/retry`);
      await api.post('/integrations/outbox/process');
      toast('Задачу перезапущено');
      renderOrder(o.id);
    })));
    body.querySelectorAll('[data-log]').forEach((tr) => tr.addEventListener('click', async () => {
      const log = await api.get(`/integrations/logs/${tr.dataset.log}`);
      body.querySelector('#log-detail').innerHTML = `
        <h3>${esc(log.method)} <span class="mono">${esc(log.url)}</span></h3>
        <p class="hint">Correlation ID: <a href="#/integrations?correlation_id=${esc(log.correlation_id)}" class="mono">${esc(log.correlation_id)}</a></p>
        <h3>Запит</h3>${jsonBlock(log.request_body || '')}
        <h3 style="margin-top:12px">Відповідь · HTTP ${log.response_code ?? '—'}</h3>${jsonBlock(log.response_body || '')}`;
    }));
  }
}

function timelineItem(e) {
  const depth = e.depth ?? 0;
  if (e.kind === 'status') {
    const from = e.from_status ? `${dict.statusMap[e.from_status]?.name} → ` : '';
    return `<li class="tl tl--status" style="--depth:0">
      <div class="tl__meta"><span>${dateTime(e.created_at)}</span><span class="mono">${esc(e.actor)}</span></div>
      <div class="tl__title">${esc(from)}${esc(dict.statusMap[e.to_status]?.name || e.to_status)}</div>
      ${e.text ? `<div class="hint">${esc(e.text)}</div>` : ''}</li>`;
  }
  if (e.kind === 'comment') {
    return `<li class="tl" style="--depth:0">
      <div class="tl__meta"><span>${dateTime(e.created_at)}</span><span class="mono">${esc(e.actor)}</span></div>
      <div>${esc(e.text)}</div></li>`;
  }
  const d = e.details || {};
  return `<li class="tl tl--automation tl--${esc(e.result)}" style="--depth:${depth}">
    <div class="tl__meta"><span>${dateTime(e.created_at)}</span><span>глибина ${depth}</span><span class="mono">${esc(e.chain_id)}</span></div>
    <div class="tl__title">${esc(e.rule_name)} ${result(e.result)}</div>
    ${d.actions?.length ? `<ul class="tl__list">${d.actions.map((a) => `<li>${esc(a)}</li>`).join('')}</ul>` : ''}
    ${d.reason ? `<div class="tl__why">${esc(d.reason)}</div>` : ''}
    ${d.error ? `<div class="tl__why" style="background:var(--bad-soft)">${esc(d.error)}</div>` : ''}
  </li>`;
}

const fact = (label, value, calc = false) => `<div class="${calc ? 'is-calc' : ''}"><dt>${esc(label)}</dt><dd>${value}</dd></div>`;

function cfInput(f, value) {
  const v = value ?? '';
  let control;
  if (f.type === 'select') {
    control = `<select class="select" name="${esc(f.code)}"><option value="">—</option>${f.options.map((opt) =>
      `<option ${opt === v ? 'selected' : ''}>${esc(opt)}</option>`).join('')}</select>`;
  } else if (f.type === 'bool') {
    control = `<label class="switch"><input type="checkbox" name="${esc(f.code)}" ${v === '1' ? 'checked' : ''}><span></span></label>`;
  } else {
    control = `<input class="input ${f.code === 'ttn' ? 'mono' : ''}" name="${esc(f.code)}" value="${esc(v)}" ${f.type === 'number' ? 'inputmode="decimal"' : ''}>`;
  }
  return `<label class="field">${esc(f.name)} <span class="hint mono">cf.${esc(f.code)}</span>${control}</label>`;
}
