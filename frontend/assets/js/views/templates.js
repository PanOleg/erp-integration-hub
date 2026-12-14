/**
 * Редактор друкованих форм і листів: Twig-шаблон ліворуч, живий перегляд на реальному
 * замовленні праворуч. Шаблон рендериться на сервері в пісочниці (sandbox).
 */
import { api } from '../api.js';
import { esc, toast, withBusy } from '../ui.js';

let state = { code: null, orderId: null, timer: null };

export async function render(root, params) {
  const [templates, orders] = await Promise.all([api.get('/templates'), api.get('/orders')]);
  state.code = params.get('code') || state.code || templates[0].code;
  state.orderId = state.orderId || orders.find((o) => o.discount > 0 || o.payment_method === 'cod')?.id || orders[0]?.id;

  root.innerHTML = `
    <header class="page-head">
      <div>
        <h1>Друковані форми</h1>
        <p>Шаблони на Twig: <code>{% if %}</code>, <code>{% for %}</code>, змінні <code>{{ order.total|money }}</code>.
           Зміни видно одразу на справжньому замовленні; перед збереженням сервер перевіряє синтаксис.</p>
      </div>
      <div class="page-head__actions">
        <label class="field">Замовлення для перегляду
          <select class="select" id="order">${orders.map((o) => `<option value="${o.id}" ${o.id === state.orderId ? 'selected' : ''}>${esc(o.number)} · ${esc(o.customer_name)}</option>`).join('')}</select>
        </label>
      </div>
    </header>
    <div class="editor">
      <nav class="editor__list" aria-label="Шаблони">
        ${templates.map((t) => `<button type="button" data-code="${esc(t.code)}" aria-current="${t.code === state.code}">
          <strong>${esc(t.name)}</strong><small>${t.kind === 'email' ? 'лист' : 'друк'} · <span class="mono">${esc(t.code)}</span></small></button>`).join('')}
        <details class="sql" style="margin-top:12px"><summary>Доступні змінні</summary>
          <p class="hint mono" style="line-height:1.8">order.number, order.total, order.subtotal, order.discount, order.margin, order.weight_kg,
          order.payment_method, order.payment_label, order.status_name, order.delivery_city<br>
          customer.name, customer.phone, customer.type, customer.company<br>
          items[] → sku, name, qty, price, line_total<br>
          warehouse.code, warehouse.city · cf.priority, cf.ttn, cf.gift_wrap<br>
          company.name, company.iban · now<br>
          фільтри: money, number_format, date, default, upper, length</p>
        </details>
      </nav>
      <div class="editor__code">
        <div class="editor__bar"><span class="lint" id="lint"></span><button type="button" class="btn btn--primary btn--sm" id="save">Зберегти шаблон</button></div>
        <textarea class="textarea" id="body" spellcheck="false" aria-label="Код шаблону"></textarea>
      </div>
      <div class="editor__preview">
        <div class="editor__bar"><span class="hint">Перегляд</span></div>
        <iframe id="preview" title="Перегляд документа" sandbox=""></iframe>
      </div>
    </div>`;

  const body = root.querySelector('#body');
  await loadTemplate(root, state.code);

  root.querySelectorAll('[data-code]').forEach((b) => b.addEventListener('click', () => {
    root.querySelectorAll('[data-code]').forEach((x) => x.setAttribute('aria-current', String(x === b)));
    loadTemplate(root, b.dataset.code);
  }));
  root.querySelector('#order').addEventListener('change', (e) => { state.orderId = Number(e.target.value); preview(root); });
  body.addEventListener('input', () => { clearTimeout(state.timer); state.timer = setTimeout(() => preview(root), 350); });
  body.addEventListener('keydown', (e) => {
    if (e.key === 'Tab') { e.preventDefault(); body.setRangeText('  ', body.selectionStart, body.selectionEnd, 'end'); }
  });
  root.querySelector('#save').addEventListener('click', (e) => withBusy(e.currentTarget, async () => {
    await api.put(`/templates/${state.code}`, { body: body.value });
    toast('Шаблон збережено — нові документи формуватимуться за ним');
  }));
}

async function loadTemplate(root, code) {
  state.code = code;
  const t = await api.get(`/templates/${code}`);
  if (!root.querySelector('#body')) return;
  root.querySelector('#body').value = t.body;
  preview(root);
}

async function preview(root) {
  const lint = root.querySelector('#lint');
  if (!lint) return; // розділ уже закрито
  try {
    const html = await api.post('/templates/preview', { body: root.querySelector('#body').value, order_id: state.orderId });
    root.querySelector('#preview').srcdoc = html;
    lint.className = 'lint is-ok';
    lint.textContent = 'Шаблон коректний';
  } catch (e) {
    lint.className = 'lint is-bad';
    lint.textContent = e.message;
  }
}
