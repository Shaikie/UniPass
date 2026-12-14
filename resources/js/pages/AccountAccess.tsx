import { Head, Link, useForm } from '@inertiajs/react';
import { button, field, panel } from '../components/TaskForm';

type Props = {mode:'forgot'|'reset'|'verify'; token?:string; email?:string; status?:string};
export default function AccountAccess({mode,token='',email='',status}:Props) {
  const form = useForm({email,token,password:'',password_confirmation:''});
  const title = mode === 'verify' ? 'Verify your email' : mode === 'forgot' ? 'Request a password reset' : 'Choose a new password';
  const target = mode === 'verify' ? '/verify-email' : mode === 'forgot' ? '/forgot-password' : '/reset-password';
  return <main className="grid min-h-screen place-items-center bg-slate-50 px-5"><Head title={title}/>
    <div className={`w-full max-w-md ${panel}`}><Link href="/" className="font-bold text-teal-800">UniPass</Link>
      <h1 className="my-4 text-2xl font-bold">{title}</h1>
      {status && <p className="mb-4 rounded-lg bg-teal-50 p-3 text-sm text-teal-950" role="status">{status}</p>}
      <form className="space-y-3" onSubmit={event => { event.preventDefault(); form.post(target); }}>
        {mode !== 'verify' && <label className="block text-sm">Email<input className={field} type="email" required autoComplete="email" value={form.data.email} onChange={event => form.setData('email',event.target.value)}/></label>}
        {mode === 'reset' && <><label className="block text-sm">New password<input required minLength={12} className={field} type="password" autoComplete="new-password" value={form.data.password} onChange={event => form.setData('password',event.target.value)}/></label><label className="block text-sm">Confirm password<input required minLength={12} className={field} type="password" autoComplete="new-password" value={form.data.password_confirmation} onChange={event => form.setData('password_confirmation',event.target.value)}/></label></>}
        {mode === 'verify' && <p className="text-sm">Send a verification link to the email address on your account.</p>}
        {Object.values(form.errors).map((error,index) => <p className="text-sm text-red-700" role="alert" key={index}>{error}</p>)}
        <button type="submit" disabled={form.processing} className={button}>{mode === 'reset' ? 'Save new password' : 'Send link'}</button>
      </form>
      <Link className="mt-4 inline-block text-sm text-teal-800 underline" href={mode==='verify' ? '/dashboard' : '/login'}>Go back</Link>
    </div>
  </main>;
}
