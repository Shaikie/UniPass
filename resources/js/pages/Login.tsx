import {useText, LanguageSwitcher} from '../i18n';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { button, field, panel } from '../components/TaskForm';

export default function Login({googleAvailable}: {googleAvailable:boolean}) {
  const {t} = useText();
  const oauthError = usePage<{errors?:{google?:string}}>().props.errors?.google;
  const form = useForm({email:'',password:'',remember:false});
  return <main className="grid min-h-screen place-items-center bg-slate-50 px-5"><Head title={t('Sign in')}/>
    <div className={`w-full max-w-md ${panel}`}><Link href="/" className="font-bold text-teal-800">UniPass</Link><div className="float-right"><LanguageSwitcher/></div><h1 className="my-4 text-2xl font-bold">{t('Sign in')}</h1>
      <form className="space-y-4" onSubmit={event => { event.preventDefault(); form.post('/login',{onFinish:() => form.reset('password')}); }}>
        <label className="block text-sm">{t('Email')}<input className={field} type="email" required autoComplete="email" value={form.data.email} onChange={event => form.setData('email',event.target.value)}/></label>
        <label className="block text-sm">{t('Password')}<input className={field} type="password" required autoComplete="current-password" value={form.data.password} onChange={event => form.setData('password',event.target.value)}/></label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.data.remember} onChange={event => form.setData('remember',event.target.checked)}/> {t('Remember me on this device')}</label>
        {Object.values(form.errors).map((error,index) => <p role="alert" className="text-sm text-red-700" key={index}>{t(error)}</p>)}
        <button disabled={form.processing} className={button} type="submit">{t('Sign in')}</button>
      </form>
      {oauthError && <p role="alert" className="mt-3 text-sm text-red-700">{t(oauthError)}</p>}
      {googleAvailable && <a href="/oauth/google" className="mt-4 inline-block rounded-xl border border-slate-300 px-3 py-2 text-sm">{t('Sign in with linked Google account')}</a>}
      <div className="mt-4 flex flex-wrap gap-4 text-sm font-semibold text-teal-800"><Link href="/register" className="underline">{t('Create account')}</Link><Link href="/forgot-password" className="underline">{t('Forgot password?')}</Link></div>
    </div>
  </main>;
}
