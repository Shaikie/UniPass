import { Head, Link, router } from '@inertiajs/react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { TaskForm, field, panel } from '../components/TaskForm';
import { money, write } from '../http';

type Invoice = {id:number; plan_code:string; status:string; amount_minor:number; currency:string};

export default function InstitutionBilling({user, organization, currentPlan, enabled, prices, invoices}: {user:{name:string}; organization:{id:number;name:string}; currentPlan:string; enabled:boolean; prices:Record<string,number>; invoices:Invoice[]}) {
  const {t,status} = useText();
  return <PortalLayout name={user.name}><Head title={t("Institution plan billing")}/>
    <section className={panel}>
      <Link href={`/workspaces/${organization.id}`} className="underline">{organization.name}</Link>
      <h1 className="my-2 text-2xl font-bold">{t("Institution plan billing")}</h1>
      <p className="my-2 text-sm">{t("Current plan: {plan}. Sample invoices are for sandbox verification only. No money is collected.", undefined, {plan:currentPlan})}</p>
      {enabled ? <TaskForm label={t("Stage sandbox invoice")} onSubmit={async form => {
        await write(`/workspaces/${organization.id}/institution-billing`, {plan:String(form.get('plan'))});
        router.reload();
        return t("Invoice staged for operator review.");
      }}>
        <label className="block text-sm">{t("Plan")}<select className={field} name="plan">{Object.entries(prices).map(([plan, price]) => <option key={plan} value={plan}>{t("{plan} · {amount} sample", undefined, {plan,amount:money(price,"TZS")})}</option>)}</select></label>
      </TaskForm> : <p>{t("Billing is disabled in this environment.")}</p>}
      <ul className="mt-4 divide-y">{invoices.map(invoice => <li className="py-2" key={invoice.id}>
        #{invoice.id} · {invoice.plan_code} · {money(invoice.amount_minor, invoice.currency)} · {status(invoice.status)}
      </li>)}</ul>
    </section></PortalLayout>;
}
