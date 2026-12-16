import {useText} from '../i18n';
import { useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import QRCode from 'qrcode';
import { PromoForm, QuoteSummary, type PromoPreview } from '../components/Checkout';
import type { CheckoutQuote } from '../fees';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, button, field, panel } from '../components/TaskForm';
import { dateInDar, money, newKey, write } from '../http';

type Ticket = { public_id:string; event_id:number; event_status:string; attendance_certificates:boolean|number; title:string; status:string; seat_label?:string; venue:string; starts_at:string };
type Hold = { hold_key:string; seat_hold_key?:string; seat_label?:string; seat_labels?:string[]; title:string; name:string; quantity:number; expires_at:string; ticket_category_id:number; currency:string; quote:CheckoutQuote };
type Payment = { id: number; title?: string; amount_minor: number; currency: string; refundable_minor: number; allows_partial: boolean|number; refund_status?: string; ticket_options: {public_id:string;seat_label?:string}[] };
type CheckoutStatus = { public_id:string; title:string; status:string; expires_at:string };
type Page = { data:Ticket[]; prev_page_url:string|null; next_page_url:string|null };

function RefundAction({payment}: {payment:Payment}) {
  const {t,status} = useText();
  const current = useRef<{signature:string; key:string} | undefined>(undefined);
  const remaining = Number(payment.refundable_minor);
  const partial = Boolean(Number(payment.allows_partial));
  const selectTickets = payment.ticket_options.length > 0;
  return <>
    {payment.refund_status && <p className="text-sm">{t('Refund status:')} {status(payment.refund_status)}</p>}
    {remaining > 0 && payment.refund_status !== 'requested' && (partial || selectTickets || !payment.refund_status) &&
      <details className="text-sm"><summary className="cursor-pointer font-medium text-teal-800">{t('Request a refund')}</summary>
        <p className="my-2">{t('A separate finance approver must review this. This only affects the sandbox.')}</p>
        <TaskForm label={t('Submit refund request')} onSubmit={async data => {
          const amount = partial ? Number(data.get('amount')) : remaining;
          const codes = data.getAll('ticket').map(String).sort();
          if (selectTickets && codes.length === 0) throw new Error(t('Choose at least one unused ticket.'));
          const signature = selectTickets ? codes.join(',') : String(amount);
          if (current.current?.signature !== signature) current.current = {signature, key:newKey()};
          await write(`/api/payments/${payment.id}/refund`, selectTickets ? {ticket_codes:codes} : {amount_minor:amount}, 'POST', current.current.key);
          current.current = undefined;
          router.reload();
          return t('Refund requested.');
        }}>
          {selectTickets && <fieldset className="space-y-2"><legend>{t('Choose the tickets to cancel and refund')}</legend>
            {payment.ticket_options.map(ticket => <label className="block" key={ticket.public_id}>
              <input name="ticket" type="checkbox" value={ticket.public_id}/> {ticket.seat_label ?? t('Ticket ending {code}', undefined, {code:ticket.public_id.slice(-8)})}
            </label>)}
          </fieldset>}
          {partial && <label className="block">{t('Refund amount (TZS)')}
            <input className={field} type="number" name="amount" required min={1} max={remaining} step={1} defaultValue={remaining}/>
          </label>}
        </TaskForm>
      </details>}
  </>;
}

function TicketCard({ ticket }: {ticket:Ticket}) {
  const {t,status} = useText();
  const [qr, setQr] = useState<{ image:string; code:string }>();
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  async function show() {
    setBusy(true); setError('');
    try {
      const response = await fetch(`/wallet/${ticket.public_id}/code`, { headers:{Accept:'application/json'}, cache:'no-store' });
      const body = await response.json();
      if (!response.ok) throw new Error(body.message || t('Code is unavailable.'));
      const image = await QRCode.toDataURL(body.code, {width:260, margin:3});
      setQr({ image, code:body.code });
    } catch(error) { setError(error instanceof Error ? error.message : t('Code is unavailable.')); }
    finally { setBusy(false); }
  }
  return <article className={panel}>
    <p className="text-xs font-semibold uppercase tracking-widest text-teal-800">{status(ticket.status)}</p>
    <h2 className="mt-2 text-xl font-bold">{ticket.title}</h2>
    <p className="mt-2 text-sm text-slate-600">{ticket.venue || t('Campus')} · {dateInDar(ticket.starts_at)}{ticket.seat_label && ` · ${ticket.seat_label}`}</p>
    {ticket.status === 'valid' && <button type="button" onClick={() => qr ? setQr(undefined) : void show()} disabled={busy} className={`mt-4 ${button}`}>{qr ? t('Hide code') : busy ? t('Loading…') : t('Show ticket code')}</button>}
    {ticket.status === 'valid' && ['published','registration_open','ongoing','closed'].includes(ticket.event_status) && <a className="ml-3 text-sm font-medium text-teal-800 underline" href={`/wallet/${ticket.public_id}/ticket.pdf`}>{t('Download admission ticket (PDF)')}</a>}
    {ticket.status === 'used' && ticket.event_status === 'completed' && !!Number(ticket.attendance_certificates) &&
      <form className="mt-4" method="post" action={`/wallet/attendance/${ticket.event_id}`}>
        <input type="hidden" name="_token" value={document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? ''}/>
        <button type="submit" className={button}>{t('Open attendance certificate')}</button>
      </form>}
    {ticket.status === 'valid' && <details className="mt-4"><summary>{t('Transfer this ticket')}</summary>
      <TaskForm label="Send transfer offer" onSubmit={async data => {
        await write(`/api/tickets/${ticket.public_id}/transfers`, {email:String(data.get('email') ?? '').trim()});
        return t('Transfer offered. The ticket stays in your wallet until accepted.');
      }}><Input label="Verified member email" name="email" type="email" /></TaskForm></details>}
    {error && <p role="alert" className="mt-2 text-sm text-red-700">{error}</p>}
    {qr && <div className="mt-4"><img src={qr.image} width="260" height="260" alt={t('UniPass QR admission ticket')} /><p className="my-2 text-sm">{t('Show this to a gate attendant. Anyone with the code can use the ticket.')}</p><code className="block select-all break-all rounded bg-slate-100 p-2 text-xs">{qr.code}</code></div>}
  </article>;
}

function HeldTicket({ hold }: {hold:Hold}) {
  const {t} = useText();
  const key = useRef<string | undefined>(undefined);
  const [promo, setPromo] = useState<PromoPreview>();
  return <div className={panel}><h3 className="font-bold">{hold.title} · {hold.name}{Boolean(hold.seat_labels?.length) && ` · ${hold.seat_labels?.join(', ')}`}</h3><p className="my-2 text-sm">{t('hold.expires','{quantity} ticket(s). Expires {when}.',{quantity:hold.quantity,when:dateInDar(hold.expires_at)})}</p>{!promo && <QuoteSummary quote={hold.quote} currency={hold.currency}/>}
    <PromoForm categoryId={hold.ticket_category_id} quantity={hold.quantity} onChange={value => {setPromo(value); key.current = undefined;}}/>
    {promo && <p>{t('Promo total: {total}',undefined,{total:money(promo.total_minor,promo.currency)})}</p>}
    <TaskForm label={t('Complete sandbox checkout')} onSubmit={async () => {
      key.current ??= newKey();
      const order = await write<{status:string}>(`/api/ticket-categories/${hold.ticket_category_id}/purchase`, { quantity:hold.quantity, hold_key:hold.hold_key, ...(hold.seat_hold_key ? {seat_hold_key:hold.seat_hold_key} : {}), expected_total_minor:promo?.total_minor ?? hold.quote.total_minor, ...(promo ? {promo_code:promo.code} : {}) }, 'POST', key.current);
      router.reload();
      return order.status === 'pending' ? t('Payment pending. Refresh your wallet for updates.') : t('Ticket ready in your wallet.');
    }} />
  </div>;
}

export default function Wallet({user, tickets, holds, payments, checkoutStatuses = []}: {user:{name:string}; tickets:Page; holds:Hold[]; payments:Payment[]; checkoutStatuses?:CheckoutStatus[]}) {
  const {t,status} = useText();
  return <PortalLayout name={user.name}><Head title={t('Ticket wallet')} />
    <h1 className="text-3xl font-bold">{t('Ticket wallet')}</h1>
    <p className="mb-6 mt-2 text-slate-600">{t('Find your current tickets and unfinished reservations here.')} <Link href="/wallet/transfers" className="font-semibold underline">{t('Manage ticket transfers')}</Link></p>
    {checkoutStatuses.length > 0 && <section className={`mb-8 ${panel}`}><h2 className="mb-3 text-xl font-bold">{t('Pending and unresolved checkouts')}</h2>
      <ul className="divide-y divide-slate-200">{checkoutStatuses.map(order => <li className="py-2 text-sm" key={order.public_id}>
        <strong>{order.title}</strong> · {order.status === 'compensated' ? t('Sandbox payment refunded') : order.status === 'review_required' ? t('Needs payment review') : order.status === 'pending' ? t('payment.awaiting','Awaiting confirmation until {when}',{when:dateInDar(order.expires_at)}) : status(order.status)}
      </li>)}</ul>
      <button className={`mt-3 ${button}`} type="button" onClick={() => router.reload()}>{t('Refresh wallet')}</button>
    </section>}
    {holds.length > 0 && <section className="mb-8 space-y-3"><h2 className="text-xl font-bold">{t('Reserved tickets')}</h2>{holds.map(hold => <HeldTicket key={hold.hold_key} hold={hold} />)}</section>}
    {!tickets.data.length && <div className={panel}>{t('No tickets on this page.')} <Link href="/#events" className="font-semibold text-teal-800 underline">{t('Explore events')}</Link>.</div>}
    <div className="grid gap-4 md:grid-cols-2">{tickets.data.map(ticket => <TicketCard key={ticket.public_id} ticket={ticket} />)}</div>
    {payments.length > 0 && <section className={`mt-8 ${panel}`}><h2 className="mb-3 text-xl font-bold">{t('Sandbox payments and refunds')}</h2>
      <ul className="divide-y divide-slate-200">{payments.map(payment => <li className="py-3" key={payment.id}>
        <p className="font-semibold">{payment.title ?? t('Sandbox payment')} · {money(payment.amount_minor, payment.currency)}</p>
        <a href={`/wallet/payments/${payment.id}/receipt`} className="text-sm font-medium text-teal-800 underline">{t('Download sandbox receipt')}</a>
        <RefundAction payment={payment}/>
      </li>)}</ul>
    </section>}
    <nav className="mt-5 flex gap-4" aria-label={t('Ticket pages')}>{tickets.prev_page_url && <Link href={tickets.prev_page_url}>{t('Previous')}</Link>}{tickets.next_page_url && <Link href={tickets.next_page_url}>{t('Next')}</Link>}</nav>
  </PortalLayout>;
}
