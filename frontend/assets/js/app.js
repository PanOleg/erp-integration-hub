/**
 * Точка входу SPA: хеш-роутер, завантаження довідників, перевірка здоров'я API.
 * Кожен розділ — модуль у views/ з функцією render(root, params).
 */
import { api } from './api.js';
import { dict, toast, withBusy, closeDrawer, errorBox } from './ui.js';
import * as overview from './views/overview.js';
import * as orders from './views/orders.js';
import * as automations from './views/automations.js';
import * as integrations from './views/integrations.js';
import * as catalog from './views/catalog.js';
import * as templates from './views/templates.js';
import * as diagnostics from './views/diagnostics.js';
import * as vision from './views/vision.js';

const ROUTES = { '': overview, orders, automations, integrations, catalog, templates, diagnostics, vision };
const view = document.getElementById('view');

/** «#/orders?status=paid» → { name: 'orders', params: URLSearchParams } */
function parseHash() {
  const [path, query = ''] = location.hash.replace(/^#\/?/, '').split('?');
  return { name: path.split('/')[0], params: new URLSearchParams(query) };
}

async function navigate() {
  const { name, params } = parseHash();
  const module = ROUTES[name] || overview;
  document.querySelectorAll('[data-route]').forEach((a) => {
    a.classList.toggle('is-active', (a.dataset.route === 'overview' ? '' : a.dataset.route) === (ROUTES[name] ? name : ''));
  });
  closeDrawer();
  window.scrollTo(0, 0);
  try {
    await module.render(view, params);
  } catch (e) {
    view.innerHTML = errorBox(e);
  }
}

async function checkHealth() {
  const el = document.getElementById('health');
  try {
    const res = await fetch('/api/health');
    el.classList.toggle('is-ok', res.ok);
    el.classList.toggle('is-down', !res.ok);
    el.textContent = res.ok ? 'API працює' : 'API недоступне';
  } catch {
    el.classList.add('is-down');
    el.textContent = 'API недоступне';
  }
}

async function loadDictionaries() {
  const data = await api.get('/dictionaries');
  dict.statuses = data.statuses;
  dict.statusMap = Object.fromEntries(data.statuses.map((s) => [s.code, s]));
  dict.customFields = data.custom_fields;
}

document.getElementById('reset-demo').addEventListener('click', (e) =>
  withBusy(e.currentTarget, async () => {
    if (!confirm('Скинути всі зміни й заново створити демо-дані?')) return;
    await api.post('/demo/reset');
    toast('Демо-дані створено заново');
    navigate();
  }),
);

window.addEventListener('hashchange', navigate);

(async () => {
  checkHealth();
  try {
    await loadDictionaries();
  } catch (e) {
    view.innerHTML = errorBox(e);
    return;
  }
  navigate();
})();
