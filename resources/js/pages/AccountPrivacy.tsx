import { Head, router } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, panel } from '../components/TaskForm';
import { write } from '../http';

type Entry = {id:number; status:string};
export default function AccountPrivacy({user,entry}:{user:{name:string}; entry?:Entry}) {
  const current = entry && ['requested','approved'].includes(entry.status);
  return <PortalLayout name={user.name}><Head title="Account privacy"/>
    <h1 className="mb-4 text-3xl font-bold">Account privacy</h1>
    <section className={panel}>
      <h2 className="text-xl font-bold">Download my data</h2>
      <p>Download an account copy without passwords, login credentials, ticket QR codes or other people's information.</p>
      <form className="mt-4 space-y-3" action="/account/privacy/export" method="post">
        <input type="hidden" name="_token" value={document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? ''}/>
        <Input name="password" label="Current password" type="password"/>
        <button className="font-semibold underline" type="submit">Download JSON</button>
      </form>
    </section>
    <section className={`mt-4 ${panel}`}>
      <h2 className="text-xl font-bold">Request account deletion review</h2>
      <p>A request does not immediately delete your account. You can withdraw it, including after review approval, while it awaits separately authorized handling. Financial and audit records are retained.</p>
      {entry && <p className="my-2 font-semibold">Request #{entry.id}: {entry.status}</p>}
      <TaskForm label={current ? 'Withdraw request' : 'Request deletion review'} onSubmit={async data => {
        await write(current ? `/account/privacy/erasure/${entry.id}/withdraw` : '/account/privacy/erasure', {password:String(data.get('password') ?? '')});
        router.reload();
        return current ? 'Request withdrawn.' : 'Request received for review.';
      }}><Input name="password" label="Current password" type="password"/></TaskForm>
    </section>
  </PortalLayout>;
}
