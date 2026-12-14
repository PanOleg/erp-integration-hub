/**
 * Клієнт REST API. Ключ береться з localStorage (за замовчуванням — демо-ключ),
 * помилки API перетворюються на ApiError з повідомленням і деталями.
 */

export const API_KEY = localStorage.getItem('apiKey') || 'demo-api-key';
const BASE = '/api/v1';

export class ApiError extends Error {
  constructor(status, payload) {
    super(payload?.error?.message || `HTTP ${status}`);
    this.status = status;
    this.details = payload?.error?.details || [];
  }
}

async function request(method, path, body) {
  const response = await fetch(BASE + path, {
    method,
    headers: {
      'X-Api-Key': API_KEY,
      Accept: 'application/json',
      ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    },
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  const isJson = (response.headers.get('content-type') || '').includes('application/json');
  const payload = isJson ? await response.json() : await response.text();
  if (!response.ok) {
    throw new ApiError(response.status, isJson ? payload : { error: { message: payload } });
  }
  return isJson ? payload.data : payload;
}

export const api = {
  get: (path) => request('GET', path),
  post: (path, body = {}) => request('POST', path, body),
  put: (path, body = {}) => request('PUT', path, body),
  /** URL для відкриття HTML-документа в новій вкладці (друк). */
  documentUrl: (id) => `${BASE}/documents/${id}?api_key=${encodeURIComponent(API_KEY)}`,
};
