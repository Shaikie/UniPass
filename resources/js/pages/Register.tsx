import { Head, Link, useForm } from '@inertiajs/react';
import { button, field, panel } from '../components/TaskForm';

export default function Register() {
  const form = useForm({name:'',email:'',password:'',password_confirmation:''});
  const fields = [{name:'name',label:'Full name',type:'text',autocomplete:'name'},{name:'email',label:'Email',type:'email',autocomplete:'email'},{name:'password',label:'Password (at least 12 characters)',type:'password',autocomplete:'new-password'},{name:'password_confirmation',label:'Confirm password',type:'password',autocomplete:'new-password'}] as const;
  return <main className="grid min-h-screen place-items-center bg-slate-50 px-5"><Head title="Create account"/>
    <div className={`w-full max-w-md ${panel}`}><Link href="/" className="font-bold text-teal-800">UniPass</Link><h1 className="my-4 text-2xl font-bold">Create account</h1>
      <form className="space-y-4" onSubmit={event => { event.preventDefault(); form.post('/register',{onFinish:()=>form.reset('password','password_confirmation')}); }}>
        {fields.map(item => <label key={item.name} className="block text-sm">{item.label}<input className={field} required type={item.type} autoComplete={item.autocomplete} value={form.data[item.name]} onChange={event => form.setData(item.name,event.target.value)} />{form.errors[item.name] && <span role="alert" className="text-red-700">{form.errors[item.name]}</span>}</label>)}
        <button disabled={form.processing} className={button} type="submit">Create account</button>
      </form>
      <Link href="/login" className="mt-4 inline-block text-sm font-semibold text-teal-800 underline">Already have an account?</Link>
    </div>
  </main>;
}
