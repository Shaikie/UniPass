import { Head, Link, useForm } from '@inertiajs/react';
import { button, field, panel } from '../components/TaskForm';

export default function Login() {
  const form = useForm({email:'',password:'',remember:false});
  return <main className="grid min-h-screen place-items-center bg-slate-50 px-5"><Head title="Sign in"/>
    <div className={`w-full max-w-md ${panel}`}><Link href="/" className="font-bold text-teal-800">UniPass</Link><h1 className="my-4 text-2xl font-bold">Sign in</h1>
      <form className="space-y-4" onSubmit={event => { event.preventDefault(); form.post('/login',{onFinish:() => form.reset('password')}); }}>
        <label className="block text-sm">Email<input className={field} type="email" required autoComplete="email" value={form.data.email} onChange={event => form.setData('email',event.target.value)}/></label>
        <label className="block text-sm">Password<input className={field} type="password" required autoComplete="current-password" value={form.data.password} onChange={event => form.setData('password',event.target.value)}/></label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={form.data.remember} onChange={event => form.setData('remember',event.target.checked)}/> Remember me on this device</label>
        {Object.values(form.errors).map((error,index) => <p role="alert" className="text-sm text-red-700" key={index}>{error}</p>)}
        <button disabled={form.processing} className={button} type="submit">Sign in</button>
      </form>
      <div className="mt-4 flex flex-wrap gap-4 text-sm font-semibold text-teal-800"><Link href="/register" className="underline">Create account</Link><Link href="/forgot-password" className="underline">Forgot password?</Link></div>
    </div>
  </main>;
}
