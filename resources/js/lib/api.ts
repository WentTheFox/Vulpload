export class ApiError extends Error {
  constructor(message: string, public status: number, public errors: Record<string, string[]> = {}) {
    super(message);
  }
}

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/** JSON request against the dashboard endpoints; failures (`{status: false}` or validation errors) throw an ApiError. */
export async function api<T = Record<string, unknown>>(
  method: 'GET' | 'POST' | 'PUT' | 'DELETE',
  url: string,
  body?: Record<string, unknown> | FormData,
): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' };
  let payload: BodyInit | undefined;
  if (body instanceof FormData) {
    payload = body;
  } else if (body) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }

  const response = await fetch(url, { method, headers, body: payload, credentials: 'same-origin' });
  if (response.status === 401 || response.status === 419) {
    window.location.reload();
  }
  let data: Record<string, unknown> = {};
  try {
    data = await response.json();
  } catch {
    // not JSON (e.g. a 413 from the web server)
  }
  if (!response.ok || data.status === false) {
    const errors = (data.errors ?? {}) as Record<string, string[]>;
    const first = Object.values(errors)[0]?.[0];
    const fallback = response.status === 413 ? 'too large' : response.statusText || 'error';
    throw new ApiError(String(data.message ?? first ?? fallback), response.status, errors);
  }
  return data as T;
}

export const get = <T>(url: string) => api<T>('GET', url);
export const post = <T>(url: string, body?: Record<string, unknown> | FormData) => api<T>('POST', url, body);
export const put = <T>(url: string, body?: Record<string, unknown>) => api<T>('PUT', url, body);
export const del = <T>(url: string) => api<T>('DELETE', url);
