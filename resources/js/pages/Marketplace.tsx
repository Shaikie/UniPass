import { Head, Link, router } from '@inertiajs/react';
import { useRef } from 'react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, field, panel } from '../components/TaskForm';
import { dateInDar, money, newKey, write } from '../http';

type Item = {id:number; name:string; description:string; currency:string; unit_price:number; vendor_name:string; event_title?:string; own_listing:boolean};
type Hold = {name:string; public_code:string; quantity:number; currency:string; quoted_unit_price:number; status?:string; expires_at:string; sandbox_checkout_required?:boolean|number; refund_status?:string};
type Props = {
  user:{id:number;name:string}; organization:{id:number;name:string}; enabled:boolean; canModerate:boolean; sandboxCheckout?:boolean; refundsEnabled?:boolean; refundQueue?:{id:number; name:string; amount_minor:number; currency:string}[];
  vendor?:{name:string;status:string}; catalog?:{data:Item[];next_page_url:string|null;prev_page_url:string|null};
  mine:Hold[]; pickup:Hold[]; events:{id:number;title:string}[]; pendingVendors:{id:number;name:string}[]; pendingOffers:Item[];
};
const read = (data:FormData,key:string) => String(data.get(key) ?? '').trim();
const expires = (value:string) => value.replace(' ','T') + 'Z';

function Offer({ item, base, own }: {item:Item;base:string;own:boolean}) {
  const {t} = useText();
  const key = useRef<{value:string;qty:number} | undefined>(undefined);
  return <article className={panel}>
    <h3 className="text-lg font-bold">{item.name}</h3>
    <p className="my-1 text-sm text-slate-600">{item.vendor_name}{item.event_title && ', '+item.event_title}</p>
    <p className="mb-3 whitespace-pre-wrap break-words">{item.description}</p>
    <p className="mb-3 font-semibold">{t("Quoted per item: {price}", undefined, {price:money(item.unit_price,item.currency)})}</p>
    {!own && <TaskForm label="Reserve for pickup" onSubmit={async data => {
      const quantity = Number(read(data,'quantity'));
      if (key.current?.qty !== quantity) key.current = {value:newKey(),qty:quantity};
      await write(base+'/offers/'+item.id+'/reserve',{quantity},'POST',key.current.value);
      key.current = undefined;
      router.reload();
      return 'Reserved. No payment was collected.';
    }}><Input label="Quantity" name="quantity" type="number" min={1} value={1}/></TaskForm>}
  </article>;
}

export default function Marketplace({ user, organization, enabled, canModerate, sandboxCheckout, refundsEnabled, refundQueue = [], vendor, catalog, mine, pickup, events, pendingVendors, pendingOffers }: Props) {
  const {t, status} = useText();
  const checkoutKeys = useRef(new Map<string, string>());
  const base = '/workspaces/'+organization.id+'/marketplace';
  async function save(path:string, data:Record<string,unknown>, message:string, method='POST') {
    await write(base+path,data,method);
    router.reload();
    return message;
  }
  function decision(target:string, id:number) {
    return <TaskForm label="Save decision" onSubmit={data => save('/moderate/'+target+'/'+id,{decision:read(data,'decision')},'Decision saved.')}>
      <label className="font-medium">{t("Decision")}<select name="decision" className={field}><option value="rejected">{t("Reject")}</option><option value="approved">{t("Approve")}</option></select></label>
    </TaskForm>;
  }

  return <PortalLayout name={user.name}><Head title={t("Campus marketplace")}/>
    <Link className="text-sm font-semibold text-teal-800" href={'/workspaces/'+organization.id}>← {organization.name}</Link>
    <h1 className="my-3 text-3xl font-bold">{t("Campus marketplace")}</h1>
    <p className="mb-6 text-slate-600">{t("Reserve approved campus goods and event add-ons for pickup. No real payment is collected.")}{sandboxCheckout && (' ' + t('Paid listings can be checked out in sandbox mode.'))}</p>
    {catalog && <section className="mb-6">
      <h2 className="mb-3 text-xl font-bold">{t("Approved listings")}</h2>
      {catalog.data.length ? <div className="grid gap-4 sm:grid-cols-2">{catalog.data.map(item => <Offer key={item.id} item={item} base={base} own={item.own_listing}/>)}</div> : <p>{t("No approved listings yet.")}</p>}
      <nav className="mt-4 flex gap-4 text-sm" aria-label={t("Marketplace pages")}>
        {catalog.prev_page_url && <Link href={catalog.prev_page_url}>{t("Previous")}</Link>}{catalog.next_page_url && <Link href={catalog.next_page_url}>{t("Next")}</Link>}
      </nav>
    </section>}
    <div className="grid gap-5 lg:grid-cols-2">
      <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("My reservations")}</h2>
        {!mine.length && <p>{t("No reservations yet.")}</p>}
        <ul className="divide-y divide-slate-200">{mine.map(item => {
          const open = item.status === 'held' && Date.parse(expires(item.expires_at)) > Date.now();
          const needsPayment = Boolean(Number(item.sandbox_checkout_required));
          const ready = (item.status === 'paid' && item.refund_status !== 'requested') || (open && !needsPayment);
          async function checkout() {
            let key = checkoutKeys.current.get(item.public_code);
            if (!key) {
              key = newKey();
              checkoutKeys.current.set(item.public_code, key);
            }
            await write(base+'/reservations/'+item.public_code+'/checkout',
              {expected_total_minor:Number(item.quoted_unit_price) * item.quantity}, 'POST', key);
            router.reload();
            return 'Sandbox payment confirmed. No money was charged.';
          }
          return <li className="space-y-1 py-3" key={item.public_code}>
            <p className="font-semibold">{item.name} × {item.quantity} · {money(Number(item.quoted_unit_price)*item.quantity,item.currency)}</p>
            <p className="text-sm">{ready ? t('Pickup code: {code}', undefined, {code:item.public_code}) : open ? t('Awaiting sandbox payment') : status(item.status === 'held' ? 'expired' : item.status ?? '')}</p>
            {item.refund_status && <p className="text-sm">{t('Refund status: {status}', undefined, {status:status(item.refund_status)})}</p>}
            {refundsEnabled && item.status === 'paid' && !item.refund_status && <TaskForm label="Request sandbox refund" onSubmit={() => save('/reservations/'+item.public_code+'/refund', {}, 'Refund sent for independent approval.')}/>}
            {open && <><p className="text-sm">{t('Expires {date}', undefined, {date:dateInDar(expires(item.expires_at))})}</p>
            {needsPayment && sandboxCheckout && <TaskForm label="Pay in sandbox" onSubmit={checkout}/>}
            <TaskForm label="Cancel reservation" onSubmit={() => save('/reservations/'+item.public_code,{action:'cancel'},'Reservation cancelled.','PATCH')}/></>}
          </li>;
        })}</ul>
      </section>
      {enabled && <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("Sell as an approved vendor")}</h2>
        {!vendor && <TaskForm label="Submit vendor application" onSubmit={data => save('/vendors',{name:read(data,'name')},'Application sent for review.')}><Input label="Business or club display name" name="name"/></TaskForm>}
        {vendor && <p className="mb-3 font-semibold">{vendor.name} · {status(vendor.status)}</p>}
        {vendor?.status === 'approved' && <TaskForm label="Submit listing for review" onSubmit={data => save('/offers',{
          name:read(data,'name'),description:read(data,'description'),unit_price:Number(read(data,'price')),stock:Number(read(data,'stock')),
          event_id:read(data,'event') ? Number(read(data,'event')) : null,
        },'Listing sent for review.')}>
          <Input label="Listing title" name="name"/><Input label="Description and pickup instructions" name="description"/>
          <Input label="Quoted price per item (TZS)" name="price" type="number" min={0}/><Input label="Stock" name="stock" type="number" min={1}/>
          <label className="block text-sm font-medium">{t("Event add-on (optional)")}<select name="event" className={field}><option value="">{t("Not tied to an event")}</option>{events.map(event => <option key={event.id} value={event.id}>{event.title}</option>)}</select></label>
        </TaskForm>}
      </section>}
      {vendor?.status === 'approved' && <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("Reservations to fulfill")}</h2>
        {!pickup.length && <p>{t("No open pickup reservations.")}</p>}
        <ul className="divide-y divide-slate-200">{pickup.map(item => <li className="py-3" key={item.public_code}>
          <p className="mb-2 text-sm">{item.name} × {item.quantity} · {item.public_code}</p>
          <TaskForm label="Confirm picked up" onSubmit={() => save('/reservations/'+item.public_code,{action:'fulfill'},'Pickup recorded.','PATCH')}/>
        </li>)}</ul>
      </section>}
      {refundQueue.length > 0 && <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("Marketplace refund decisions")}</h2>
        {refundQueue.map(refund => <article key={refund.id} className="mb-3 rounded border p-3">
          <p className="font-semibold">{refund.name} · {money(refund.amount_minor, refund.currency)}</p>
          <TaskForm label="Record refund decision" onSubmit={data => save('/refunds/'+refund.id+'/decision', {decision:read(data,'decision')}, 'Refund decision recorded.')}>
            <label className="block text-sm">{t("Decision")}<select name="decision" className={field}><option value="rejected">{t("Reject")}</option><option value="approved">{t("Approve sandbox refund")}</option></select></label>
          </TaskForm>
        </article>)}
      </section>}
      {canModerate && <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("Moderation queue")}</h2>
        {!pendingVendors.length && !pendingOffers.length && <p>{t("Nothing is waiting for review.")}</p>}
        {pendingVendors.map(item => <details key={'v'+item.id} className="mb-3 rounded-lg border border-slate-200 p-3"><summary className="cursor-pointer">{t('Vendor: {name}', undefined, {name:item.name})}</summary>{decision('vendor',item.id)}</details>)}
        {pendingOffers.map(item => <details key={'p'+item.id} className="mb-3 rounded-lg border border-slate-200 p-3"><summary className="cursor-pointer">{item.name} · {item.vendor_name}</summary><p>{item.description} · {money(item.unit_price,item.currency)}</p>{decision('offer',item.id)}</details>)}
      </section>}
    </div>
  </PortalLayout>;
}
