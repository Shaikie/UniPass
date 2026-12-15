import {useText} from '../i18n';
import { useState, type FormEvent, type ReactNode } from 'react';

export const field = 'w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-slate-900 focus:outline-2 focus:outline-teal-600';
export const button = 'rounded-xl bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 disabled:opacity-50';
export const panel = 'min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6';

export function Input({ label, name, type = 'text', required = true, min, value }: { label:string; name:string; type?:string; required?:boolean; min?:number; value?:string|number }) {
  const {t} = useText();
  return <label className="block space-y-1 text-sm font-medium"><span>{t(label)}</span><input className={field} type={type} name={name} required={required} min={min} defaultValue={value} /></label>;
}

export function TaskForm({ children, onSubmit, label, reset = true }: { children?:ReactNode; onSubmit:(data:FormData)=>Promise<string>; label:string; reset?:boolean }) {
  const {t} = useText();
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ error:boolean; text:string }>();
  async function submit(event:FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const form = event.currentTarget;
    setBusy(true);
    setMessage(undefined);
    try {
      setMessage({ error:false, text:await onSubmit(new FormData(form)) });
      if (reset) form.reset();
    } catch(error) {
      setMessage({ error:true, text:error instanceof Error ? error.message : t('Something went wrong.') });
    } finally { setBusy(false); }
  }
  return <form onSubmit={submit} className="space-y-3">
    {children}
    <button disabled={busy} className={button} type="submit">{busy ? t('Working…') : t(label)}</button>
    {message && <p role={message.error ? 'alert' : 'status'} className={message.error ? 'text-sm text-red-700' : 'text-sm text-teal-800'}>{t(message.text)}</p>}
  </form>;
}
