import { preferredLanguage } from './i18n';
export async function write<T>(url: string, data: Record<string, unknown> = {}, method = 'POST', key?: string): Promise<T> {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '';
  const cookie = document.cookie.split('; ').find(value => value.startsWith('XSRF-TOKEN='));
  const csrfHeader:Record<string,string> = cookie ? {'X-XSRF-TOKEN':decodeURIComponent(cookie.slice('XSRF-TOKEN='.length))} : {'X-CSRF-TOKEN':csrf};
  const response = await fetch(url, {
    method, credentials: 'same-origin',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...csrfHeader, ...(key ? { 'Idempotency-Key': key } : {}) },
    body: JSON.stringify(data),
  });
  if (response.status === 204) return undefined as T;
  const result = await response.json().catch(() => ({}));
  if (!response.ok) {
    if (response.status === 419 || response.status === 401) throw new Error('Your session expired. Refresh the page and sign in again.');
    throw new Error(Object.values(result.errors ?? {}).flat().join(' ') || result.message || 'The request could not be completed.');
  }
  return result as T;
}

export function newKey(): string {
  return Array.from(crypto.getRandomValues(new Uint8Array(20)), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

export function money(amount: number | null | undefined, currency = 'TZS'): string {
  return `${currency} ${Number(amount ?? 0).toLocaleString(preferredLanguage() === 'sw' ? 'sw-TZ' : 'en-TZ')}`;
}

export function dateInDar(value: string): string {
  return new Date(value).toLocaleString(preferredLanguage() === 'sw' ? 'sw-TZ' : 'en-TZ', { timeZone: 'Africa/Dar_es_Salaam', dateStyle: 'medium', timeStyle: 'short' });
}
