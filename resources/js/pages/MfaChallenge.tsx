import { Head, Link, useForm } from '@inertiajs/react';
import { button, field, panel } from '../components/TaskForm';

export default function MfaChallenge() {
  const form = useForm({code:''});
  return <main className="grid min-h-screen place-items-center bg-slate-50 px-5"><Head title="Verify sign-in"/>
    <section className={'w-full max-w-md '+panel}>
      <h1 className="mb-3 text-2xl font-bold">Verify sign-in</h1>
      <p className="mb-4 text-sm text-slate-600">Enter a current code from your authenticator app or use an unused recovery code.</p>
      <form className="space-y-4" onSubmit={e => {e.preventDefault(); form.post('/mfa/challenge',{onFinish:() => form.reset('code')});}}>
        <label className="block text-sm font-medium">Verification code<input autoComplete="one-time-code" autoCapitalize="none" type="text" required maxLength={30} className={field} value={form.data.code} onChange={event => form.setData('code',event.target.value)}/></label>
        {form.errors.code && <p role="alert" className="text-sm text-red-700">{form.errors.code}</p>}
        <button type="submit" className={button} disabled={form.processing}>Verify and sign in</button>
      </form>
      <Link className="mt-4 inline-block text-sm text-teal-800 underline" href="/login">Back to sign in</Link>
    </section>
  </main>;
}
