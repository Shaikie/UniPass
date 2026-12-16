import {useText} from '../i18n';
import { useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { TaskForm, field } from './TaskForm';
import { dateInDar, money, newKey, write } from '../http';
import { quoteCheckout, type FeeRule, type CheckoutQuote } from '../fees';

export type Category = { id:number; name:string; price_minor:number; currency:string; per_order_limit:number; inventory:number; sold:number; sales_start?:string; sales_end?:string };
export type Campaign = { id:number; title:string; description?:string; target_minor?:number; fixed_amount_minor?:number; raised_minor?:number; allow_anonymous?:boolean; currency:string; checkout_fee?:FeeRule };
export function QuoteSummary({quote, currency}: {quote:CheckoutQuote; currency:string}) {
  const {t} = useText();
  return <p className="my-2 text-sm">
    <strong>{t('Sandbox total:')} {money(quote.total_minor,currency)}</strong>
    {quote.fee_minor > 0 && <span className="block text-slate-600">{t('Service fee:')} {money(quote.fee_minor,currency)} {quote.payer === 'organizer' ? t('(covered by organizer)') : t('(included in total)')}</span>}
  </p>;
}
function Waitlist({category, seated}: {category:Category;seated:boolean}) {
  const {t} = useText();
  const [claimed, setClaimed] = useState(false);
  return <details className="mt-3 text-sm"><summary>{t('Ticket waitlist')}</summary>
    <p className="my-2">{seated ? t('Request adjacent seats for your group. When the full block is available and it is your turn, claim it and pay from your wallet.') : t('Groups are served in order. When tickets are available for your entire group, claim a 10-minute hold and pay from your wallet. Queue entries expire within 24 hours.')}</p>
    <TaskForm label={t('Update waitlist')} reset={false} onSubmit={async data => {
      const operation = String(data.get('operation'));
      const result = await write<{status:string;position?:number;quantity?:number}>(`/api/ticket-categories/${category.id}/waitlist`, {
        operation, ...(operation === 'join' ? {quantity:Number(data.get('quantity'))} : {}),
      });
      setClaimed(result.status === 'claimed');
      return result.status === 'claimed' ? t('Tickets held. Open your wallet to finish checkout.') :
        result.status === 'queued' ? t('waitlist.position','Position {position}, for {quantity} ticket(s).',{position:result.position ?? 0,quantity:result.quantity ?? 0}) : t('Not in the queue.');
    }}>
      <label className="block">{t('Action')}<select name="operation" className={field}><option value="status">{t('Check my position')}</option><option value="join">{t('Join the waitlist')}</option><option value="claim">{t('Claim tickets')}</option><option value="leave">{t('Leave the waitlist')}</option></select></label>
      <label className="block">{t('Group size (joining only)')}<input name="quantity" type="number" min="1" max={Math.min(category.per_order_limit, category.inventory)} defaultValue="1" className={field}/></label>
    </TaskForm>
    {claimed && <Link className="mt-2 inline-block text-teal-800 underline" href="/wallet">{t('Open ticket wallet')}</Link>}
  </details>;
}
export type PromoPreview = { code:string; quantity:number; total_minor:number; discount_minor:number; fee_minor:number; currency:string };
export function PromoForm({categoryId, quantity, onChange}: {categoryId:number; quantity:number; onChange:(value:PromoPreview|undefined)=>void}) {
  const {t} = useText();
  const [code, setCode] = useState('');
  return <details className="my-2"><summary className="cursor-pointer text-sm">{t('Have a promo code?')}</summary>
    <TaskForm label="Preview promo total" reset={false} onSubmit={async () => {
      onChange(undefined);
      const normalized = code.trim().toUpperCase();
      const value = await write<Omit<PromoPreview, 'code'|'quantity'>>(`/api/ticket-categories/${categoryId}/promo-quote`, {code:normalized,quantity});
      onChange({...value, code:normalized, quantity});
      return t('Discount {discount}. Fee {fee}. Total {total}.',undefined,{
        discount:money(value.discount_minor,value.currency),fee:money(value.fee_minor,value.currency),total:money(value.total_minor,value.currency),
      });
    }}>
      <label className="block text-sm">{t('Promo code')}<input value={code} onChange={e => {setCode(e.target.value); onChange(undefined);}} required maxLength={32} className={field}/></label>
    </TaskForm>
  </details>;
}

export function Buy({ category, signedIn, seatedEvent, rule, access = "member" }: {category:Category; signedIn:boolean; seatedEvent?:number;rule?:FeeRule;access?:"member"|"guest"|"verify"|"unavailable"}) {
  const {t} = useText();
  const key = useRef<{value:string; body:string} | undefined>(undefined);
  const [result, setResult] = useState('');
  const [visibleQty, setVisibleQty] = useState(1);
  const [promo, setPromo] = useState<PromoPreview>();
  const activePromo = promo?.quantity === (seatedEvent ? 1 : visibleQty) ? promo : undefined;
  const pricing = (quantity:number) => activePromo?.quantity === quantity
    ? {promo_code:activePromo.code, expected_total_minor:activePromo.total_minor}
    : {expected_total_minor:quote(quantity).total_minor};
  const quote = (qty:number) => quoteCheckout(Number(category.price_minor) * qty, rule);
  const [seats, setSeats] = useState<{id:number;label:string}[]>();
  const [loading, setLoading] = useState(false);
  const [seatError, setSeatError] = useState('');
  const seatHold = useRef<{id:number;key:string} | undefined>(undefined);
  async function loadSeats() {
    setLoading(true); setSeatError('');
    try {
      const response = await fetch(`/api/events/${seatedEvent}/seats`, {headers:{Accept:'application/json'}});
      if (!response.ok) throw new Error(response.status === 403 ? t('An active membership is required.') : t('Seats are not available right now.'));
      setSeats((await response.json()).seats);
    } catch (error) { setSeatError(error instanceof Error ? error.message : t('Could not load seats.')); }
    finally { setLoading(false); }
  }
  const eligible = signedIn && (access === "member" || access === "guest");
  const remaining = Math.max(0, Number(category.inventory) - Number(category.sold));
  const now = Date.now();
  const opens = category.sales_start && Date.parse(category.sales_start) > now ? category.sales_start : null;
  const closed = category.sales_end && Date.parse(category.sales_end) <= now;
  if (opens || closed) return <div className="rounded-xl border border-slate-300 bg-white p-3 text-slate-900">
    <p className="text-sm font-semibold">{category.name}</p>
    <p className="text-sm">{opens ? `${t('Ticket sales open')}: ${dateInDar(opens)}` : t('Ticket sales are closed.')}</p>
  </div>;
  return <div className="rounded-xl border border-slate-300 bg-white p-3 text-slate-900">
    <p className="mb-2 flex justify-between gap-3 text-sm font-semibold"><span>{category.name}</span><span>{money(category.price_minor,category.currency)}</span></p>
    {eligible && remaining > 0 && <PromoForm key={visibleQty} categoryId={category.id} quantity={seatedEvent ? 1 : visibleQty} onChange={setPromo}/>}
    {remaining > 0 && activePromo && <p className="my-2 text-sm font-semibold">{t('Total with {code}: {total}',undefined,{code:activePromo.code,total:money(activePromo.total_minor,activePromo.currency)})}</p>}
    {remaining > 0 && !activePromo && <QuoteSummary quote={quote(seatedEvent ? 1 : visibleQty)} currency={category.currency}/>}
    {remaining < 1 ? <p className="text-sm">{t('Sold out')}</p> : !signedIn ? <Link href="/login" className="text-sm font-semibold text-teal-800 underline">{t('Sign in for tickets')}</Link> :
      access === "verify" ? <Link href="/verify-email" className="text-sm font-semibold text-teal-800 underline">{t('Verify your email to buy as a guest.')}</Link> :
      access === "unavailable" ? <p className="text-sm">{t('An active membership is required.')}</p> :
      seatedEvent ? <>
        <p className="text-sm">{t('One seat per checkout.')}</p>
        <button type="button" disabled={loading} className="my-2 text-sm font-semibold text-teal-800 underline" onClick={() => void loadSeats()}>{loading ? t('Loading…') : t('Refresh available seats')}</button>
        {seatError && <p role="alert" className="text-sm text-red-700">{seatError}</p>}
        {seats && (seats.length > 0 ? <TaskForm label={t('Book seat in sandbox')} onSubmit={async data => {
          const id = Number(data.get('seat_id'));
          if (seatHold.current?.id !== id) {
            const held = await write<{hold_key:string}>(`/api/events/${seatedEvent}/seat-holds`,{seat_id:id});
            seatHold.current = {id,key:held.hold_key};
            key.current = undefined;
          }
          const body = `${id}:${JSON.stringify(pricing(1))}`;
          if (key.current?.body !== body) key.current = {value:newKey(),body};
          const order = await write<{status:string}>(`/api/ticket-categories/${category.id}/purchase`,{quantity:1,seat_hold_key:seatHold.current.key,...pricing(1)},'POST',key.current.value);
          setSeats(seats.filter(seat => seat.id !== id));
          seatHold.current = undefined; key.current = undefined; setResult('purchase');
          return order.status === 'pending' ? t('Seat held while sandbox payment is pending. No money was charged.') : t('Seat booked. No money was charged.');
        }}><label className="block text-sm">{t('Seat')}<select name="seat_id" required className={field}>{seats.map(seat => <option key={seat.id} value={seat.id}>{seat.label}</option>)}</select></label></TaskForm> : <p>{t('No seats available.')}</p>)}
      </> : <TaskForm label={t('Get sandbox ticket')} onSubmit={async data => {
        const quantity = Number(data.get('quantity'));
        const action = data.has('hold') ? 'reserve' : 'purchase';
        const body = `${quantity}:${action}:${JSON.stringify(pricing(quantity))}`;
        if (key.current?.body !== body) key.current = {value:newKey(), body};
        const result = await write<{status:string}>(`/api/ticket-categories/${category.id}/${action}`,action === 'purchase' ? {quantity,...pricing(quantity)} : {quantity},'POST',key.current.value);
        key.current = undefined;
        setResult(action);
        return action === 'reserve' ? t('Held for 10 minutes.') : result.status === 'pending' ? t('Payment pending. Check your ticket wallet for updates.') : t('Checkout complete. No money was charged.');
      }}>
        <label className="block text-sm">{t('Quantity')}<input type="number" min="1" max={Math.min(remaining, category.per_order_limit)} name="quantity" value={visibleQty || ''} onChange={event => {setVisibleQty(Number(event.currentTarget.value)); setPromo(undefined);}} className={field} required /></label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" name="hold"/> {t('Hold for 10 minutes instead')}</label>
      </TaskForm>}
    {signedIn && access === "member" && <Waitlist category={category} seated={Boolean(seatedEvent)} />}
    {result && <Link className="mt-2 inline-block text-sm font-semibold text-teal-800 underline" href="/wallet">{t('Open ticket wallet')}</Link>}
  </div>;
}

export function Contribute({ campaign, signedIn, sandboxAutoEnabled = false }: {campaign:Campaign; signedIn:boolean; sandboxAutoEnabled?:boolean}) {
  const {t,status} = useText();
  const key = useRef<{value:string; body:string} | undefined>(undefined);
  const [receipt, setReceipt] = useState('');
  const scheduleKey = useRef<{value:string; body:string} | undefined>(undefined);
  const [scheduled, setScheduled] = useState(false);
  const [kind, setKind] = useState(campaign.fixed_amount_minor ? 'monthly' : 'installments');
  const [auto, setAuto] = useState(false);
  const [displayAmount, setDisplayAmount] = useState(Number(campaign.fixed_amount_minor ?? 0));
  if (!signedIn) return <Link href="/login" className="text-sm font-semibold text-teal-800 underline">{t('Sign in to contribute')}</Link>;
  return <>{Boolean(campaign.fixed_amount_minor) && <Link className="text-sm underline" href={`/campaigns/${campaign.id}/participation`}>{t("My campaign progress")}</Link>}<TaskForm label={t('Make sandbox contribution')} reset={false} onSubmit={async data => {
    const amount_minor = Number(campaign.fixed_amount_minor ?? data.get('amount'));
    const anonymous = data.has('anonymous');
    const body = JSON.stringify({amount_minor,anonymous});
    if (key.current?.body !== body) key.current = {value:newKey(), body};
    const result = await write<{public_id:string;status:string}>(`/api/campaigns/${campaign.id}/contribute`, {amount_minor,anonymous,expected_total_minor:quoteCheckout(amount_minor,campaign.checkout_fee).total_minor}, 'POST', key.current.value);
    key.current = undefined;
    setReceipt(result.public_id);
    return result.status === 'confirmed' ? t('Sandbox contribution confirmed. No money was charged.') : (result.status === 'pending' ? t('Waiting for sandbox confirmation. No money was charged.') : t('contribution.result','This sandbox request is {status}.',{status:status(result.status)}));
  }}>
    {campaign.fixed_amount_minor ? <p className="text-sm">{t('Fixed contribution:')} {money(campaign.fixed_amount_minor,campaign.currency)}</p> : <label className="block text-sm">{t('Amount (TZS)')}<input type="number" name="amount" min="1" max="100000000" value={displayAmount || ''} onChange={event => setDisplayAmount(Number(event.currentTarget.value))} className={field} required/></label>}
    {displayAmount > 0 && <QuoteSummary quote={quoteCheckout(displayAmount,campaign.checkout_fee)} currency={campaign.currency}/>}
    {campaign.allow_anonymous && <label className="flex items-center gap-2 text-sm"><input name="anonymous" type="checkbox"/> {t('Contribute anonymously')}</label>}
  </TaskForm>{receipt && <p className="mt-2 break-all text-xs">{t('Reference:')} {receipt}</p>}
  <details className="mt-3">
    <summary className="cursor-pointer text-sm font-semibold">{t('Plan multiple contributions')}</summary>
    <p className="my-2 text-sm">{t('Installments split a total weekly. A monthly schedule repeats the entered amount. No real payments are taken.')}</p>
    <TaskForm label={t('Create contribution schedule')} onSubmit={async form => {
      const kind = String(form.get('kind'));
      const amount_minor = Number(campaign.fixed_amount_minor ?? form.get('amount'));
      const count = Number(form.get('count'));
      const automatic = sandboxAutoEnabled && kind === 'monthly' && form.has('sandbox_auto');
      const input = {kind, amount_minor, count, ...(automatic ? {sandbox_auto_limit_minor:Number(form.get('sandbox_auto_limit'))} : {})};
      const body = JSON.stringify(input);
      if (scheduleKey.current?.body !== body) scheduleKey.current = {value:newKey(), body};
      await write(`/api/campaigns/${campaign.id}/schedules`, {...input, key:scheduleKey.current.value});
      scheduleKey.current = undefined;
      setAuto(false);
      setScheduled(true);
      return t('Schedule created. No payment has been collected.');
    }}>
      <label className="block text-sm">{t('Schedule')}<select className={field} name="kind" value={kind} onChange={event => {setKind(event.currentTarget.value); setAuto(false);}}>
        {!campaign.fixed_amount_minor && <option value="installments">{t('Weekly installments')}</option>}
        <option value="monthly">{t('Monthly contributions')}</option>
      </select></label>
      {!campaign.fixed_amount_minor && <label className="block text-sm">{t('Total for installments, or amount per month')}<input className={field} type="number" name="amount" min="1" max="100000000" required/></label>}
      <label className="block text-sm">{t('Number of payments')}<input className={field} type="number" name="count" min="2" max="24" required/></label>
      {sandboxAutoEnabled && kind === 'monthly' && <>
        <label className="block text-sm"><input name="sandbox_auto" type="checkbox" checked={auto} onChange={event=>setAuto(event.currentTarget.checked)}/> {t('Simulate monthly payments automatically')}</label>
        {auto && <label className="block text-sm">{t('Maximum per payment, including fees (TZS)')}<input className={field} name="sandbox_auto_limit" type="number" min="1" max="200000000" step="1" required/></label>}
        <p className="text-sm">{t('Sandbox only. A payment is simulated on its due date, not after a missed date. Cancel the schedule to stop future payments.')}</p>
      </>}
    </TaskForm>
    {scheduled && <Link className="text-sm font-semibold text-teal-800 underline" href="/contribution-schedules">{t('Open my contribution schedules')}</Link>}
  </details></>;
}
