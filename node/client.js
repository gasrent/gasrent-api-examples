// Minimal gasrent API client (Node 18+, global fetch).
export const BASE = process.env.GASRENT_BASE || 'https://gasrent.click/api/v1';

export async function api(path, { method = 'GET', body, auth = true, headers = {} } = {}) {
  const h = { ...headers };
  if (body !== undefined) h['Content-Type'] = 'application/json';
  if (auth) {
    if (!process.env.GASRENT_KEY) throw new Error('Set GASRENT_KEY');
    h['X-API-KEY'] = process.env.GASRENT_KEY;
  }
  const res = await fetch(`${BASE}${path}`, {
    method,
    headers: h,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(`${res.status} ${data.error_code || 'error'}`);
    err.status = res.status;
    err.errorCode = data.error_code;
    throw err;
  }
  return data;
}

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
