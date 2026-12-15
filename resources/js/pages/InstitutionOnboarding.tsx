import { Head, Link, router } from '@inertiajs/react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, panel } from '../components/TaskForm';
import { write } from '../http';

type Application = {id:number; name:string; slug:string; status:string; organization_id?:number};

export default function InstitutionOnboarding({user, verified, applications}: {user:{name:string}; verified:boolean; applications:Application[]}) {
  const {t,status} = useText();
  return <PortalLayout name={user.name}><Head title={t("University onboarding")}/>
    <section className={panel}><h1 className="text-2xl font-bold">{t("Request a university workspace")}</h1>
      <p className="my-3 text-sm">{t("An operator confirms your authority with the institution before approving the request. This form does not grant access.")}</p>
      {verified ? <TaskForm label="Submit onboarding request" onSubmit={async form => {
        await write('/institutions/onboarding', {name:String(form.get('name') ?? '').trim(), slug:String(form.get('slug') ?? '').trim()});
        router.reload(); return 'Request submitted for operator review.';
      }}>
        <Input name="name" label="University name"/>
        <Input name="slug" label="Workspace identifier (e.g. example-university)"/>
      </TaskForm> : <p>{t("Verify your email to submit a request.")}</p>}
      <ul className="mt-4 divide-y">{applications.map(item => <li key={item.id} className="py-2">
        <strong>{item.name}</strong> · {status(item.status)} {item.organization_id && <Link href={`/workspaces/${item.organization_id}`} className="underline">{t("Open workspace")}</Link>}
      </li>)}</ul>
    </section></PortalLayout>;
}
