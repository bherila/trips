/** A refused request: `message` is the server's own words, `fields` its first message for each field. */
export class ApiError extends Error {
  constructor(message: string, readonly status: number, readonly fields: Record<string, string> = {}, readonly data: unknown = null) {
    super(message);
    this.name = 'ApiError';
  }
}

export function noAnswer(): ApiError {
  return new ApiError('You seem to be offline. Check your connection and try again.', 0);
}

function describe(status: number, body: unknown): ApiError {
  const data = (typeof body === 'object' && body !== null ? body : {}) as { message?: string; errors?: Record<string, string[]> };
  const fields = Object.fromEntries(Object.entries(data.errors ?? {}).map(([name, messages]) => [name, messages[0] ?? '']));
  if (status === 401 || status === 419) return new ApiError('You were signed out. Reload the page and sign in again.', status);
  if (status === 429) return new ApiError('That was too many in a short time. Wait a little and try again.', status);
  if (status >= 500) return new ApiError('Something went wrong on our side. Try again.', status);

  return new ApiError(data.message || 'That did not work. Try again.', status, fields, body);
}

/** `patience` is how many milliseconds to wait for an answer. Give it only for what is safe to send twice. */
export async function send<T = unknown>(method: 'GET' | 'POST' | 'PUT' | 'DELETE', url: string, body?: unknown, patience?: number): Promise<T> {
  let response: Response;
  let text: string;
  const stop = new AbortController();
  const timer = patience === undefined ? undefined : setTimeout(() => stop.abort(), patience);
  try {
    response = await fetch(url, {
      method,
      credentials: 'same-origin',
      redirect: 'error',
      signal: stop.signal,
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
        ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
      },
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    text = await response.text();
  } catch {
    throw noAnswer();
  } finally {
    clearTimeout(timer);
  }
  let data: unknown = null;
  try {
    data = text === '' ? null : JSON.parse(text);
  } catch {
    // An HTML error page: the status decides the message.
  }
  // Intercepted requests may return a Wi-Fi sign-in page, even with a success status.
  if (response.redirected || [408, 502, 503, 504, 511].includes(response.status)) throw noAnswer();
  if (response.ok && response.status !== 204 && (data === null || typeof data !== 'object')) throw noAnswer();
  if (!response.ok && data === null && text.trimStart().startsWith('<') && response.status < 500) throw noAnswer();
  if (!response.ok) throw describe(response.status, data);

  return data as T;
}
