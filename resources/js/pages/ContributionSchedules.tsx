import { Head, Link, router } from '@inertiajs/react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { TaskForm, panel } from '../components/TaskForm';
import { money, write } from '../http';

type Installment = {id:number; sequence:number; amount_minor:number; currency:string; due_on:string; status:string; refunded_principal_minor:number; quote:{total_minor:number; fee_minor:number}};
type Plan = { sandbox_auto_limit_minor:number|null; id:number; title:string; kind:string; cancelled_at:string|null; installments:Installment[] };

export default function ContributionSchedules({user, plans, today, sandboxAutoEnabled = false}:{user:{name:string}; today:string; sandboxAutoEnabled?:boolean; plans:{data:Plan[]; prev_page_url:string|null; next_page_url:string|null}}) {
  const {t,status} = useText();
  return <PortalLayout name={user.name}><Head title={t("Contribution schedules")}/>
    <h1 className="text-2xl font-bold">{t("My contribution schedules")}</h1>
    <p className="my-2 text-sm">{t("Schedules do not charge real money. Start payments manually unless you enabled monthly simulation.")}</p>
    {!plans.data.length && <Link href="/#campaigns" className="underline">{t("Find a campaign to support")}</Link>}
    <div className="mt-5 space-y-4">{plans.data.map(plan => <article className={panel} key={plan.id}>
      <h2 className="font-bold">{plan.title}</h2>
      {!plan.cancelled_at && plan.sandbox_auto_limit_minor && <p className="text-sm">{sandboxAutoEnabled
        ? t('Monthly simulation enabled, up to {amount} each payment.', undefined, {amount:money(plan.sandbox_auto_limit_minor)})
        : t('Monthly simulation is disabled in this environment.')}</p>}
      <p className="my-2 text-sm">{plan.kind === 'monthly' ? t("Monthly schedule") : t("Weekly installments")} · {status(plan.cancelled_at ? 'cancelled' : plan.installments.every(i => i.status === 'confirmed') ? 'completed' : 'active')}</p>
      <ul className="divide-y">{plan.installments.map(item => <li className="py-2 text-sm" key={item.id}>
        <p>#{item.sequence} · {item.due_on} · {money(item.amount_minor, item.currency)} · {status(item.status)}</p>
        {item.status === 'confirmed' && item.refunded_principal_minor > 0 && <p>{t("Partially refunded: {amount}. No new payment is due for this installment.", undefined, {amount:money(item.refunded_principal_minor,item.currency)})}</p>}
        {!plan.cancelled_at && item.due_on <= today && !['pending', 'confirmed', 'review_required'].includes(item.status) &&
          <TaskForm label={t("Pay {amount} in sandbox", undefined, {amount:money(item.quote.total_minor,item.currency)})} onSubmit={async () => {
            const result = await write<{status:string}>(`/contribution-schedules/${plan.id}/installments/${item.id}/pay`, {expected_total_minor:item.quote.total_minor});
            router.reload();
            return result.status === 'confirmed' ? 'Payment confirmed in sandbox.' : 'Payment awaiting confirmation.';
          }}/>}
      </li>)}</ul>
      {!plan.cancelled_at && !plan.installments.every(i => i.status === 'confirmed') && <TaskForm label="Cancel unpaid schedule" onSubmit={async () => {
        await write(`/contribution-schedules/${plan.id}`, {}, 'DELETE'); router.reload(); return 'Schedule cancelled. Existing payments are unaffected.';
      }}/>}
    </article>)}</div>
    <p className="mt-4 flex gap-5">{plans.prev_page_url && <Link href={plans.prev_page_url}>{t("Previous")}</Link>}{plans.next_page_url && <Link href={plans.next_page_url}>{t("Next")}</Link>}</p>
  </PortalLayout>;
}
