import {useText} from '../i18n';
import { Head, Link, router } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, field, panel } from '../components/TaskForm';
import { money, write } from '../http';
import { EventCard, type ListedEvent } from './Welcome';

type Order = { id:number; public_id:string; status:string; total_minor:number; currency:string; tickets?:{id:number;status:string}[]; payment?:{id:number; status:string; provider:string} };
type Institution = { id:number; name:string };
type Membership = { id:number; status:string; organization?: Institution & {type:string} };
type Verification = { id:number; status:string; institution:string };
type Notice = { id:string; title:string; body:string; read_at?:string };
type Props = { user:{name:string;email_verified_at?:string}; orders:Order[]; memberships:Membership[]; institutions:Institution[]; verifications:Verification[]; notifications:Notice[]; memberEvents:ListedEvent[] };

export default function Dashboard({user, orders=[], memberships=[], institutions=[], verifications=[], notifications=[], memberEvents=[]}:Props) {
  const {t,status} = useText();
  const ticketCount = orders.reduce((sum, order) => sum + (order.tickets?.length ?? 0), 0);
  return <PortalLayout name={user.name}><Head title={t('My portal')} />
    <header className="mb-6"><p className="text-sm font-semibold uppercase tracking-widest text-teal-800">{t('Campus portal')}</p><h1 className="mt-2 text-3xl font-bold tracking-tight sm:text-4xl">{t('portal.welcome','Welcome, {name}',{name:user.name})}</h1></header>
    {!user.email_verified_at && <p className="mb-4 text-sm"><Link className="font-semibold text-teal-800 underline" href="/verify-email">{t('Verify your email address')}</Link></p>}<div className="grid gap-3 sm:grid-cols-3">{[[t('Recent orders'), orders.length], [t('Tickets in these orders'), ticketCount], [t('Active memberships'), memberships.length]].map(([label, value]) => <div key={label} className={panel}><span className="text-sm text-slate-600">{label}</span><p className="mt-2 text-3xl font-bold tabular-nums">{value}</p></div>)}</div>
    <div className="mt-6 grid gap-5 xl:grid-cols-2">
      <section id="orders" className={panel}><div className="mb-3 flex items-center justify-between gap-2"><h2 className="text-xl font-bold">{t('My orders')}</h2><Link href="/wallet" className="text-sm font-semibold text-teal-800 underline">{t('Ticket wallet')}</Link></div>
        {!orders.length ? <p className="text-sm text-slate-600">{t('No orders yet.')} <Link className="text-teal-800 underline" href="/#events">{t('Find a campus event')}</Link>.</p> : <ul className="divide-y divide-slate-200">{orders.map(order => <li key={order.id} className="py-3 text-sm"><p className="break-all font-medium">{t('Order')} {order.public_id}</p><p>{status(order.status)} · {t('portal.tickets','{quantity} ticket(s)',{quantity:order.tickets?.length ?? 0})} · {money(order.total_minor, order.currency)}</p>
          {order.payment?.status === 'confirmed' && order.payment.provider === 'sandbox' && order.total_minor > 0 && (order.tickets?.length ?? 0) > 1 && <Link href="/wallet" className="font-semibold underline">{t('Refund options')}</Link>}
          {order.payment?.status === 'confirmed' && order.payment.provider === 'sandbox' && order.total_minor > 0 && (order.tickets?.length ?? 0) === 1 && !order.tickets?.some(ticket => ticket.status === 'used') && <details className="mt-2"><summary className="cursor-pointer text-teal-800">{t('Refund options')}</summary><div className="mt-2"><TaskForm label={t('Refund and cancel tickets')} onSubmit={async () => { await write(`/api/payments/${order.payment?.id}/refund`, {amount_minor: order.total_minor}); router.reload(); return t('Refund requested.'); }}><p className="text-xs">{t('This cancels the entire order. No real money is transferred.')}</p></TaskForm></div></details>}
        </li>)}</ul>}
      </section>
      <section id="workspaces" className={panel}><h2 className="mb-3 text-xl font-bold">{t('My workspaces')}</h2>
        {memberships.length === 0 && <p className="text-sm text-slate-600">{t('No memberships yet. Submit a student request below for your college to review.')}</p>}
        <ul className="space-y-2">{memberships.map(m => <li key={m.id} className="rounded-lg border border-slate-200 p-3">{m.organization && <Link href={`/workspaces/${m.organization.id}`} className="font-semibold text-teal-800 underline">{m.organization.name}</Link>}<p className="text-sm text-slate-600">{status(m.status)}</p></li>)}</ul>
      </section>
      <section className={panel}><h2 className="mb-3 text-xl font-bold">{t('Request student membership')}</h2>
        {institutions.length ? <TaskForm label={t('Send verification request')} onSubmit={async data => {
          await write('/api/student-verifications',{organization_id:Number(data.get('organization_id')),student_number:String(data.get('student_number'))});
          router.reload();
          return t('Request submitted for review.');
        }}><label className="block text-sm">{t('Institution')}<select name="organization_id" className={field}>{institutions.map(institution => <option key={institution.id} value={institution.id}>{institution.name}</option>)}</select></label><Input label={t('Registration number')} name="student_number"/></TaskForm> : <p className="text-sm text-slate-600">{t('No institutions are accepting requests right now.')}</p>}
        <ul className="mt-3 space-y-1 text-sm">{verifications.map(row => <li key={row.id}>{row.institution} · <strong>{status(row.status)}</strong></li>)}</ul>
      </section>
      <section className={panel}><h2 className="mb-3 text-xl font-bold">{t('Notifications')}</h2>
        {!notifications.length && <p className="text-sm text-slate-600">{t('You’re all caught up.')}</p>}
        <div className="divide-y divide-slate-200">{notifications.map(notice => <article key={notice.id} className="py-3"><h3 className="font-semibold">{notice.title}</h3><p className="my-1 text-sm">{notice.body}</p>{!notice.read_at && <TaskForm label={t('Mark as read')} onSubmit={async () => { await write(`/api/notifications/${notice.id}/read`); router.reload(); return t('Read.'); }}/>}</article>)}</div>
      </section>
    </div>
    {memberEvents.length > 0 && <section className="mt-6"><h2 className="mb-3 text-xl font-bold">{t('Members-only events')}</h2><div className="grid gap-4 md:grid-cols-2">{memberEvents.map(event => <EventCard key={event.id} event={event} signedIn />)}</div></section>}
  </PortalLayout>;
}
