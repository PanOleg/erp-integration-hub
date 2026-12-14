/**
 * Інтеграції: журнал обміну (запит/відповідь, фільтр за correlation ID),
 * черга outbox з ретраями, налаштування збою перевізника та курсів валют.
 */
import { api } from '../api.js';
import { esc, result, dateTime, jsonBlock, toast, withBusy, tabs, bindTabs, loading } from '../ui.js';

const SYSTEMS = { shop: 'Інтернет-магазин', carrier: 'Служба доставки', supplier: 'Постачальник', email: 'Email' };

export async function render(root, params) {
  const initialTab = params.get('tab') || 'logs';

  root.innerHTML = `
    <header class="page-head">
      <div>
        <h1>Інтеграції</h1>
        <p>Кожен виклик зовнішньої системи записується повністю, секрети маскуються. Correlation ID зв'язує
           вебхук магазину, автоматизації, задачу в черзі й виклик перевізника в одну історію.</p>
      </div>
      <div class="page-head__actions">
        <button type="button" class="btn" id="sync">Оновити трекінг ТТН</button>
        <button type="button" class="btn btn--primary" id="process">Обробити чергу зараз</button>
      </div>
    </header>
    ${tabs([['logs', 'Журнал обміну'], ['outbox', 'Черга задач'], ['settings', 'Налаштування та збої']], initialTab)}
    <div id="tab"></div>`;

  const show = (tab) => TABS[tab](root.querySelector('#tab'), params);
  bindTabs(root, show);
  show(initialTab);

  root.querySelector('#process').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
    const res = await api.post('/integrations/outbox/process');
    toast(res.processed.length ? res.processed.map((p) => `#${p.id} ${p.result}`).join(' · ') : 'Черга порожня — нічого обробляти');
    show(root.querySelector('[data-tab][aria-selected="true"]').dataset.tab);
  }));
  root.querySelector('#sync').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
    const r = await api.post('/integrations/carrier/sync-tracking');
    toast(`Перевірено ${r.checked} ТТН, доставлено ${r.delivered}${r.errors.length ? `, помилок ${r.errors.length}` : ''}`);
  }));
}

const TABS = {
  async logs(el, params) {
    el.innerHTML = `
      <div class="toolbar">
        <select class="select" id="f-system" aria-label="Система"><option value="">Усі системи</option>
          ${Object.entries(SYSTEMS).map(([k, v]) => `<option value="${k}" ${params.get('system') === k ? 'selected' : ''}>${v}</option>`).join('')}</select>
        <select class="select" id="f-status" aria-label="Статус"><option value="">Усі статуси</option>
          <option value="success">Успіх</option><option value="error">Помилка</option><option value="duplicate">Дубль</option></select>
        <input class="input mono" id="f-cid" placeholder="correlation ID" value="${esc(params.get('correlation_id') || '')}" aria-label="Correlation ID">
      </div>
      <div class="split">
        <div class="panel panel--flush table-wrap" id="log-list">${loading()}</div>
        <aside class="panel sticky" id="log-view"><p class="hint" style="margin:0">Оберіть запис, щоб побачити запит і відповідь.</p></aside>
      </div>`;

    const load = async () => {
      const q = new URLSearchParams();
      for (const [id, key] of [['f-system', 'system'], ['f-status', 'status'], ['f-cid', 'correlation_id']]) {
        const v = el.querySelector(`#${id}`).value.trim();
        if (v) q.set(key, v);
      }
      const rows = await api.get(`/integrations/logs?${q}`);
      el.querySelector('#log-list').innerHTML = `<table class="table">
        <thead><tr><th></th><th>Час</th><th>Система</th><th>Операція</th><th class="num">HTTP</th><th>Статус</th><th>Замовлення</th></tr></thead>
        <tbody>${rows.map((l) => `<tr class="is-clickable" data-id="${l.id}">
          <td title="${l.direction === 'in' ? 'вхідний' : 'вихідний'}">${l.direction === 'in' ? '⬇' : '⬆'}</td>
          <td class="hint">${dateTime(l.created_at)}</td>
          <td>${esc(SYSTEMS[l.system] || l.system)}</td>
          <td class="mono">${esc(l.operation)}</td>
          <td class="num">${l.response_code ?? '—'}</td>
          <td>${result(l.status)}</td>
          <td class="mono">${esc(l.order_number || '')}</td></tr>`).join('') || '<tr><td class="empty" colspan="7">Записів немає</td></tr>'}
        </tbody></table>`;
      el.querySelectorAll('[data-id]').forEach((tr) => tr.addEventListener('click', () => showLog(el, tr.dataset.id)));
    };
    el.querySelectorAll('select').forEach((s) => s.addEventListener('change', load));
    el.querySelector('#f-cid').addEventListener('change', load);
    await load();
  },

  async outbox(el) {
    const { jobs, stats } = await api.get('/integrations/outbox');
    el.innerHTML = `
      <p class="muted">Задачі створюють правила автоматизацій. Воркер забирає їх кожні 2 секунди; при тимчасовому збої (5xx, таймаут)
        повторює з експоненційною затримкою 5 → 10 → 20 → 40 с. Помилка даних (4xx) одразу переводить задачу в <span class="res res--dead">dead</span>.</p>
      <p>${Object.entries(stats).map(([k, v]) => `${result(k)} ${v}`).join(' &nbsp; ')}</p>
      <div class="panel panel--flush table-wrap"><table class="table">
        <thead><tr><th>#</th><th>Тип</th><th>Замовлення</th><th>Статус</th><th class="num">Спроби</th><th>Наступна спроба</th><th>Остання помилка</th><th></th></tr></thead>
        <tbody>${jobs.map((j) => `<tr>
          <td class="mono">${j.id}</td><td class="mono">${esc(j.type)}</td>
          <td><a class="mono" href="#/orders?open=${j.order_id}">${esc(j.order_number || '')}</a></td>
          <td>${result(j.status)}</td><td class="num">${j.attempts}/${j.max_attempts}</td>
          <td class="hint">${['retry', 'pending'].includes(j.status) ? dateTime(j.next_attempt_at) : '—'}</td>
          <td class="hint" style="max-width:360px">${esc(j.last_error || '')}</td>
          <td>${['dead', 'retry'].includes(j.status) ? `<button type="button" class="btn btn--sm" data-retry="${j.id}">Повторити</button>` : ''}
              <a class="btn btn--sm btn--ghost" href="#/integrations?correlation_id=${esc(j.correlation_id)}" title="Усі виклики цього ланцюжка">Логи</a></td>
        </tr>`).join('') || '<tr><td class="empty" colspan="8">Черга порожня</td></tr>'}</tbody></table></div>`;

    el.querySelectorAll('[data-retry]').forEach((b) => b.addEventListener('click', () => withBusy(b, async () => {
      await api.post(`/integrations/outbox/${b.dataset.retry}/retry`);
      toast('Задачу повернуто в чергу');
      TABS.outbox(el);
    })));
  },

  async settings(el) {
    const s = await api.get('/integrations/settings');
    el.innerHTML = `
      <div class="grid-2" style="margin-top:0">
        <section class="panel">
          <h2>Перевірка стійкості</h2>
          <div class="setting">
            <div><strong>Збій служби доставки</strong><div class="hint">Мок перевізника відповідає 503. Переведіть замовлення в «Комплектується»
              й дивіться на вкладці «Черга задач», як ростуть спроби та затримка. Вимкніть — задача пройде сама.</div></div>
            <label class="switch"><input type="checkbox" id="chaos" ${s['carrier.chaos_mode'] === '1' ? 'checked' : ''} aria-label="Збій перевізника"><span></span></label>
          </div>
        </section>
        <section class="panel">
          <h2>Курси валют для імпорту прайсів</h2>
          <div class="setting"><label for="rate-eur">EUR → UAH</label><input class="input" id="rate-eur" value="${esc(s['rate.EUR'])}" style="width:110px"></div>
          <div class="setting"><label for="rate-usd">USD → UAH</label><input class="input" id="rate-usd" value="${esc(s['rate.USD'])}" style="width:110px"></div>
          <button type="button" class="btn btn--primary" id="save-rates">Зберегти курси</button>
        </section>
      </div>`;

    el.querySelector('#chaos').addEventListener('change', (e) => withBusy(null, async () => {
      await api.put('/integrations/settings', { 'carrier.chaos_mode': e.target.checked ? '1' : '0' });
      toast(e.target.checked ? 'Перевізник тепер відповідає 503' : 'Перевізник знову працює');
    }));
    el.querySelector('#save-rates').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
      await api.put('/integrations/settings', { 'rate.EUR': el.querySelector('#rate-eur').value, 'rate.USD': el.querySelector('#rate-usd').value });
      toast('Курси збережено');
    }));
  },
};

async function showLog(el, id) {
  const log = await api.get(`/integrations/logs/${id}`);
  el.querySelector('#log-view').innerHTML = `
    <h2>${esc(log.method)} · ${result(log.status)} ${log.response_code ? `HTTP ${log.response_code}` : ''}</h2>
    <dl class="kv">
      <dt>URL</dt><dd class="mono">${esc(log.url)}</dd>
      <dt>Операція</dt><dd class="mono">${esc(log.operation)}</dd>
      <dt>Тривалість</dt><dd>${log.duration_ms} мс</dd>
      <dt>Correlation ID</dt><dd><a class="mono" href="#/integrations?correlation_id=${esc(log.correlation_id)}">${esc(log.correlation_id)}</a></dd>
      ${log.order_id ? `<dt>Замовлення</dt><dd><a href="#/orders?open=${log.order_id}">відкрити</a></dd>` : ''}
      ${log.error ? `<dt>Помилка</dt><dd style="color:var(--bad)">${esc(log.error)}</dd>` : ''}
    </dl>
    <h3>Заголовки запиту</h3>${jsonBlock(log.request_headers || {})}
    <h3 style="margin-top:12px">Тіло запиту</h3>${jsonBlock(log.request_body || '')}
    <h3 style="margin-top:12px">Відповідь</h3>${jsonBlock(log.response_body || '')}`;
}
