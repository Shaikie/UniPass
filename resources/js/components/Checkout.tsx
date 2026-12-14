import { useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { TaskForm, field } from './TaskForm';
import { money, newKey, write } from '../http';

export type Category = { id:number; name:string; price_minor:number; currency:string; per_order_limit:number; inventory:number; sold:number };
export type Campaign = { id:number; title:string; description?:string; target_minor?:number; fixed_amount_minor?:number; raised_minor?:number; allow_anonymous?:boolean; currency:string };
export function Buy({ category, signedIn, seatedEvent }: {category:Category; signedIn:boolean; seatedEvent?:number}) {
  const key = useRef<{value:string; body:string} | undefined>(undefined);
  const [result, setResult] = useState('');
  const [seats, setSeats] = useState<{id:number;label:string}[]>();
  const [loading, setLoading] = useState(false);
  const [seatError, setSeatError] = useState('');
  const seatHold = useRef<{id:number;key:string} | undefined>(undefined);
  async function loadSeats() {
    setLoading(true); setSeatError('');
    try {
      const response = await fetch(`/api/events/${seatedEvent}/seats`, {headers:{Accept:'application/json'}});
      if (!response.ok) throw new Error(response.status === 403 ? 'An active membership is required.' : 'Seats are not available right now.');
      setSeats((await response.json()).seats);
    } catch (error) { setSeatError(error instanceof Error ? error.message : 'Could not load seats.'); }
    finally { setLoading(false); }
  }
  const remaining = Math.max(0, Number(category.inventory) - Number(category.sold));
  return <div className="rounded-xl border border-slate-300 bg-white p-3 text-slate-900">
    <p className="mb-2 flex justify-between gap-3 text-sm font-semibold"><span>{category.name}</span><span>{money(category.price_minor,category.currency)}</span></p>
    {remaining < 1 ? <p className="text-sm">Sold out</p> : !signedIn ? <Link href="/login" className="text-sm font-semibold text-teal-800 underline">Sign in for tickets</Link> :
      seatedEvent ? <>
        <p className="text-sm">One seat per checkout.</p>
        <button type="button" disabled={loading} className="my-2 text-sm font-semibold text-teal-800 underline" onClick={() => void loadSeats()}>{loading ? 'Loading…' : 'Refresh available seats'}</button>
        {seatError && <p role="alert" className="text-sm text-red-700">{seatError}</p>}
        {seats && (seats.length > 0 ? <TaskForm label="Book seat in sandbox" onSubmit={async data => {
          const id = Number(data.get('seat_id'));
          if (seatHold.current?.id !== id) {
            const held = await write<{hold_key:string}>(`/api/events/${seatedEvent}/seat-holds`,{seat_id:id});
            seatHold.current = {id,key:held.hold_key};
            key.current = undefined;
          }
          key.current ??= {value:newKey(),body:`${id}`};
          await write(`/api/ticket-categories/${category.id}/purchase`,{quantity:1,seat_hold_key:seatHold.current.key},'POST',key.current.value);
          setSeats(seats.filter(seat => seat.id !== id));
          seatHold.current = undefined; key.current = undefined; setResult('purchase');
          return 'Seat booked. No money was charged.';
        }}><label className="block text-sm">Seat<select name="seat_id" required className={field}>{seats.map(seat => <option key={seat.id} value={seat.id}>{seat.label}</option>)}</select></label></TaskForm> : <p>No seats available.</p>)}
      </> : <TaskForm label="Get sandbox ticket" onSubmit={async data => {
        const quantity = Number(data.get('quantity'));
        const action = data.has('hold') ? 'reserve' : 'purchase';
        const body = `${quantity}:${action}`;
        if (key.current?.body !== body) key.current = {value:newKey(), body};
        await write(`/api/ticket-categories/${category.id}/${action}`,{quantity},'POST',key.current.value);
        key.current = undefined;
        setResult(action);
        return action === 'reserve' ? 'Held for 10 minutes.' : 'Checkout complete. No money was charged.';
      }}>
        <label className="block text-sm">Quantity<input type="number" min="1" max={Math.min(remaining, category.per_order_limit)} name="quantity" defaultValue="1" className={field} required /></label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" name="hold"/> Hold for 10 minutes instead</label>
      </TaskForm>}
    {result && <Link className="mt-2 inline-block text-sm font-semibold text-teal-800 underline" href="/wallet">Open ticket wallet</Link>}
  </div>;
}

export function Contribute({ campaign, signedIn }: {campaign:Campaign; signedIn:boolean}) {
  const key = useRef<{value:string; body:string} | undefined>(undefined);
  const [receipt, setReceipt] = useState('');
  if (!signedIn) return <Link href="/login" className="text-sm font-semibold text-teal-800 underline">Sign in to contribute</Link>;
  return <><TaskForm label="Make sandbox contribution" reset={false} onSubmit={async data => {
    const amount_minor = Number(campaign.fixed_amount_minor ?? data.get('amount'));
    const anonymous = data.has('anonymous');
    const body = JSON.stringify({amount_minor,anonymous});
    if (key.current?.body !== body) key.current = {value:newKey(), body};
    const result = await write<{public_id:string;status:string}>(`/api/campaigns/${campaign.id}/contribute`, {amount_minor,anonymous}, 'POST', key.current.value);
    key.current = undefined;
    setReceipt(result.public_id);
    return result.status === 'confirmed' ? 'Sandbox contribution confirmed. No money was charged.' : (result.status === 'pending' ? 'Waiting for sandbox confirmation. No money was charged.' : 'This sandbox request is ' + result.status.replaceAll('_', ' ') + '.');
  }}>
    {campaign.fixed_amount_minor ? <p className="text-sm">Fixed contribution: {money(campaign.fixed_amount_minor,campaign.currency)}</p> : <label className="block text-sm">Amount (TZS)<input type="number" name="amount" min="1" max="100000000" className={field} required/></label>}
    {campaign.allow_anonymous && <label className="flex items-center gap-2 text-sm"><input name="anonymous" type="checkbox"/> Contribute anonymously</label>}
  </TaskForm>{receipt && <p className="mt-2 break-all text-xs">Reference: {receipt}</p>}</>;
}
