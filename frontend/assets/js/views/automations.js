/**
 * Автоматизації: правила, згруповані за подіями-тригерами, вмикання/вимикання,
 * редагування JSON умов і дій, журнал спрацювань (з фільтром зациклень).
 */
import { api } from '../api.js';
import { esc, result, dateTime, toast, withBusy, openDrawer, jsonBlock } from '../ui.js';

let meta = null;

export async function render(root) {
  const data = await api.get('/automations');
  meta = data.meta;
  const byEvent = Object.keys(meta.events).map((event) => [event, data.rules.filter((r) => r.event === event)]);

  root.innerHTML = `
    <header class="page-head">
      <div>
        <h1>Автоматизації</h1>
        <p>Тригер (подія) → умови → дії. Правила виконуються за пріоритетом, кожне бачить актуальний стан замовлення.
           Дія «змінити статус» запускає наступну хвилю правил — це каскад.</p>
      </div>
    </header>

    <div class="callout">
      <strong>Перевірте захист від зациклення.</strong> Увімкніть обидва правила з позначкою ⚠ ДЕМО, відкрийте нове замовлення
      з оплатою карткою й переведіть його в «Підтверджено». Правила почнуть перекидати статус туди-назад, а рушій зупинить
      цикл на другому колі й запише <span class="res res--loop_blocked">цикл заблоковано</span> із поясненням.
    </div>

    <div class="panel panel--flush">
      ${byEvent.map(([event, rules]) => `
        <section class="event-group">
          <h2>${esc(meta.events[event])} <code>${esc(event)}</code></h2>
          ${rules.map(ruleRow).join('')}
        </section>`).join('')}
    </div>

    <section class="panel panel--flush" style="margin-top:20px">
      <div class="toolbar" style="padding:16px 20px 0">
        <h2 style="margin:0">Журнал спрацювань</h2>
        <select class="select" id="run-filter" aria-label="Результат">
          <option value="">Усі</option><option value="executed">Виконані</option>
          <option value="failed">З помилкою</option><option value="loop_blocked">Заблоковані цикли</option>
        </select>
      </div>
      <div class="table-wrap" id="runs"></div>
    </section>`;

  root.querySelectorAll('[data-toggle]').forEach((input) =>
    input.addEventListener('change', () => withBusy(null, async () => {
      await api.put(`/automations/${input.dataset.toggle}`, { is_active: input.checked });
      input.closest('.rule').classList.toggle('is-off', !input.checked);
      toast(input.checked ? 'Правило увімкнено' : 'Правило вимкнено');
    })),
  );
  root.querySelectorAll('[data-edit]').forEach((btn) =>
    btn.addEventListener('click', () => editRule(data.rules.find((r) => r.id === Number(btn.dataset.edit)), root)),
  );

  const filter = root.querySelector('#run-filter');
  filter.addEventListener('change', () => loadRuns(root, filter.value));
  loadRuns(root, '');
}

function ruleRow(r) {
  return `<article class="rule ${r.is_active ? '' : 'is-off'}">
    <span class="rule__prio" title="Пріоритет">${r.priority}</span>
    <div>
      <div class="rule__name">${esc(r.name)}</div>
      <div class="rule__desc">${esc(r.description)}</div>
      <div class="rule__logic">
        <span>якщо</span><div class="chips">${r.conditions.length ? r.conditions.map(condChip).join('') : '<span class="chip">завжди</span>'}</div>
        <span>то</span><div class="chips">${r.actions.map(actionChip).join('')}</div>
      </div>
    </div>
    <div class="rule__side">
      <label class="switch" title="Увімкнено"><input type="checkbox" data-toggle="${r.id}" ${r.is_active ? 'checked' : ''} aria-label="Увімкнути правило ${esc(r.name)}"><span></span></label>
      <div class="rule__stats">
        ${Number(r.runs_executed) ? `<span class="res res--executed" title="Виконано">${r.runs_executed}</span>` : ''}
        ${Number(r.runs_failed) ? `<span class="res res--failed" title="Помилки">${r.runs_failed}</span>` : ''}
        ${Number(r.runs_blocked) ? `<span class="res res--loop_blocked" title="Заблоковані цикли">${r.runs_blocked}</span>` : ''}
      </div>
      <button type="button" class="btn btn--sm btn--ghost" data-edit="${r.id}">Редагувати</button>
    </div>
  </article>`;
}

function condChip(c) {
  if (c.any) return `<span class="chip">(${c.any.map((x) => esc(condText(x))).join(' або ')})</span>`;
  return `<span class="chip">${esc(condText(c))}</span>`;
}
const condText = (c) => `${c.field} ${meta.operators[c.op] || c.op}${c.value !== undefined ? ` ${Array.isArray(c.value) ? c.value.join(', ') : c.value}` : ''}`;

function actionChip(a) {
  const params = Object.values(a.params || {}).join(', ');
  return `<span class="chip chip--action">${esc(meta.actions[a.type] || a.type)}${params ? `: ${esc(params)}` : ''}</span>`;
}

function editRule(rule, root) {
  openDrawer(`
    <h1 id="drawer-title">${esc(rule.name)}</h1>
    <p class="hint">Умови й дії зберігаються як JSON — так само, як конфігурація автоматизацій в ERP. Сервер перевіряє структуру перед збереженням.</p>
    <div class="stack">
      <label class="field">Назва<input class="input" id="r-name" value="${esc(rule.name)}"></label>
      <label class="field">Пріоритет (менше — раніше)<input class="input" id="r-prio" type="number" value="${rule.priority}"></label>
      <label class="field">Умови<textarea class="textarea" id="r-cond" rows="8">${esc(JSON.stringify(rule.conditions, null, 2))}</textarea></label>
      <label class="field">Дії<textarea class="textarea" id="r-act" rows="10">${esc(JSON.stringify(rule.actions, null, 2))}</textarea></label>
      <div class="toolbar"><button type="button" class="btn btn--primary" id="r-save">Зберегти правило</button></div>
      <div>
        <h3>Доступні оператори</h3>${jsonBlock(meta.operators)}
        <h3 style="margin-top:12px">Доступні дії</h3>${jsonBlock(meta.actions)}
      </div>
    </div>`);

  document.getElementById('r-save').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
    let conditions, actions;
    try {
      conditions = JSON.parse(document.getElementById('r-cond').value);
      actions = JSON.parse(document.getElementById('r-act').value);
    } catch (err) {
      throw new Error(`Невалідний JSON: ${err.message}`);
    }
    await api.put(`/automations/${rule.id}`, {
      name: document.getElementById('r-name').value,
      priority: Number(document.getElementById('r-prio').value),
      conditions, actions,
    });
    toast('Правило збережено');
    render(root);
  }));
}

async function loadRuns(root, filter) {
  const runs = await api.get(`/automations/runs?limit=80${filter ? `&result=${filter}` : ''}`);
  root.querySelector('#runs').innerHTML = `<table class="table">
    <thead><tr><th>Час</th><th>Правило</th><th>Замовлення</th><th>Ланцюжок</th><th class="num">Глибина</th><th>Результат</th><th>Що зроблено</th></tr></thead>
    <tbody>${runs.map((r) => `<tr>
      <td class="hint">${dateTime(r.created_at)}</td>
      <td>${esc(r.rule_name)}</td>
      <td><a class="mono" href="#/orders?open=${r.order_id}">${esc(r.order_number || '')}</a></td>
      <td class="mono hint">${esc(r.chain_id)}</td>
      <td class="num">${r.depth}</td>
      <td>${result(r.result)}</td>
      <td class="hint">${esc(r.details?.reason || r.details?.error || (r.details?.actions || []).join('; '))}</td>
    </tr>`).join('') || '<tr><td class="empty" colspan="7">Записів немає</td></tr>'}</tbody></table>`;
}
