/**
 * Спільні хелпери інтерфейсу: екранування, форматування, сповіщення,
 * шухляда (drawer), підсвітка JSON, дрібні компоненти.
 */

/** Екранування для безпечної вставки в HTML через шаблонні рядки. */
export const esc = (value) =>
  String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

const moneyFmt = new Intl.NumberFormat('uk-UA', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
export const money = (v) => `${moneyFmt.format(Number(v) || 0)} ₴`;
export const num = (v, digits = 0) => new Intl.NumberFormat('uk-UA', { maximumFractionDigits: digits }).format(Number(v) || 0);

export const dateTime = (v) => {
  if (!v) return '—';
  const d = new Date(String(v).replace(' ', 'T'));
  // Нерозривний пробіл: дата й час не розриваються в таблицях.
  return d.toLocaleString('uk-UA', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }).replace(', ', '\u00a0');
};
export const time = (v) => (v ? new Date(String(v).replace(' ', 'T')).toLocaleTimeString('uk-UA') : '—');

export const PAYMENT = { card: 'Картка онлайн', cod: 'Накладений платіж', invoice: 'За рахунком' };
export const SOURCE = { shop: 'Сайт', manual: 'Менеджер', marketplace: 'Маркетплейс' };

/** Довідник статусів (заповнюється при старті застосунку). */
export const dict = { statuses: [], statusMap: {}, customFields: [] };

export function statusPill(code) {
  const s = dict.statusMap[code] || { name: code, color: '#7C8794' };
  return `<span class="pill" style="--dot:${esc(s.color)}">${esc(s.name)}</span>`;
}

export const result = (value) => `<span class="res res--${esc(value)}">${esc(RESULT_LABELS[value] || value)}</span>`;
const RESULT_LABELS = {
  executed: 'виконано', failed: 'помилка', loop_blocked: 'цикл заблоковано', running: 'виконується',
  success: 'успіх', error: 'помилка', duplicate: 'дубль',
  pending: 'в черзі', processing: 'обробка', retry: 'повтор', done: 'готово', dead: 'dead',
};

// ---------- Сповіщення ----------
export function toast(message, kind = 'ok') {
  const el = document.createElement('div');
  el.className = `toast${kind === 'bad' ? ' toast--bad' : ''}`;
  el.textContent = message;
  document.getElementById('toasts').append(el);
  setTimeout(() => el.remove(), 4200);
}

/** Обгортка для кнопок: блокує кнопку на час запиту й показує помилку. */
export async function withBusy(button, action) {
  if (button) button.disabled = true;
  try {
    return await action();
  } catch (e) {
    toast(e.details?.length ? `${e.message}: ${e.details.join('; ')}` : e.message, 'bad');
    return undefined;
  } finally {
    if (button) button.disabled = false;
  }
}

// ---------- Шухляда ----------
const drawer = () => document.getElementById('drawer');
let onDrawerClose = null;

export function openDrawer(html, onClose = null) {
  document.getElementById('drawer-body').innerHTML = html;
  drawer().hidden = false;
  onDrawerClose = onClose;
  drawer().querySelector('.drawer__panel').focus?.();
}
export function closeDrawer() {
  drawer().hidden = true;
  if (onDrawerClose) onDrawerClose();
  onDrawerClose = null;
}
export const drawerBody = () => document.getElementById('drawer-body');

document.addEventListener('click', (e) => {
  if (e.target.closest('[data-close]')) closeDrawer();
});
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !drawer().hidden) closeDrawer();
});

// ---------- JSON ----------
/** Гарний JSON із підсвіткою. Приймає рядок або об'єкт. */
export function jsonBlock(value) {
  let text = value;
  if (typeof value === 'string') {
    try { text = JSON.stringify(JSON.parse(value), null, 2); } catch { text = value; }
  } else {
    text = JSON.stringify(value, null, 2);
  }
  const html = esc(text ?? '').replace(
    /(&quot;(?:\\.|[^&]|&(?!quot;))*?&quot;)(\s*:)?|\b(true|false|null)\b|(-?\d+(?:\.\d+)?)/g,
    (m, str, colon, bool, number) => {
      if (str) return colon ? `<span class="k">${str}</span>${colon}` : `<span class="s">${str}</span>`;
      if (bool) return `<span class="b">${bool}</span>`;
      return `<span class="n">${number}</span>`;
    },
  );
  return `<pre class="code">${html || '—'}</pre>`;
}

/** Вкладки: повертає HTML кнопок; клік перемикає [data-tab-panel]. */
export function tabs(items, active) {
  return `<div class="tabs" role="tablist">${items
    .map(([id, label]) => `<button type="button" role="tab" data-tab="${id}" aria-selected="${id === active}">${esc(label)}</button>`)
    .join('')}</div>`;
}
export function bindTabs(root, onChange) {
  root.querySelectorAll('[data-tab]').forEach((btn) =>
    btn.addEventListener('click', () => {
      root.querySelectorAll('[data-tab]').forEach((b) => b.setAttribute('aria-selected', String(b === btn)));
      onChange(btn.dataset.tab);
    }),
  );
}

export const loading = () => '<div class="loading">Завантаження…</div>';
export const errorBox = (e) => `<div class="err">${esc(e.message)}</div>`;
