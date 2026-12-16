import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useText } from '../i18n';
import OrganizationBrand, {type Brand} from '../components/OrganizationBrand';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, field, panel } from '../components/TaskForm';
import { dateInDar, money, write } from '../http';

type Tenant = { id:number; name:string; type?:string };
type Event = { id:number; title:string; fee_type?:string; description?:string; venue?:string; status:string; starts_at?:string; ends_at?:string; visibility?:string; allow_guests?:boolean; capacity?:number; event_seats_count?:number; attendance_certificates?:boolean; cover_available?:boolean; ticket_categories?:{id:number; name:string; sold:number; inventory:number; price_minor:number; currency:string; sales_start?:string; sales_end?:string}[] };
type VenueLayout = {id:number; name:string; venue:string};
type Campaign = { id:number; title:string; status:string; fee_type:string; description:string|null; target_minor:number|null; fixed_amount_minor:number|null; deadline:string|null; allow_anonymous:boolean; currency:string; net_confirmed_minor:number; accepts_contributions:boolean; overdue_minor:number; today_minor:number; upcoming_minor:number; processing_minor:number; last_review_reason?:string|null };
type CampaignReview = Pick<Campaign,'id'|'title'|'description'|'fee_type'|'target_minor'|'fixed_amount_minor'|'deadline'|'allow_anonymous'|'currency'>;
type Expense = { id:number; description:string; required_approvals:number; already_reviewed:boolean; status:string; created_by:number; amount_minor:number; currency:string };
type Refund = { id: number; amount_minor: number; currency: string; payment_status?:string };
type Entry = { id:number; name:string; direction:string; amount_minor:number; currency:string; description:string; posted_at:string };
type Handover = { id:number; from_user_id:number; to_user_id:number; status:string; payload?:{note?:string} };
type Props = { user:{name:string;id:number}; organization:Tenant; brand?:Brand; canEditBrand?:boolean; marketplace:boolean; eventModeration?:boolean; eventReviews?:Event[]; campaignReviews?:CampaignReview[]; abilities:Record<string,boolean>; events:Event[]; venueLayouts?:VenueLayout[]; campaigns:Campaign[]; expenses:Expense[]; refunds:Refund[]; latePayments:Refund[]; ledger:Entry[]; handovers:Handover[]; successors:Tenant[]; verifications:{id:number; name:string; student_number:string}[] };
const value = (data:FormData, key:string) => String(data.get(key) ?? '').trim();
const number = (data:FormData, key:string) => Number(data.get(key));
const optional = (data:FormData, key:string) => value(data,key) || null;
const cutoff = (data:FormData, key:string) => new Date(`${value(data,key)}:00+03:00`).toISOString();
const salesWindow = (data:FormData) => ({sales_start:value(data,'sales_start') ? cutoff(data,'sales_start') : null, sales_end:value(data,'sales_end') ? cutoff(data,'sales_end') : null});
const toLocal = (date?:string) => date ? new Date(new Date(date).getTime() + 10800000).toISOString().slice(0,16) : '';
async function save(url:string, data:Record<string,unknown>, result:string, method='POST') {
  await write(url, data, method);
  router.reload();
  return result;
}

function CampaignFields({campaign}: {campaign?:Campaign}) {
  const {t} = useText();
  return <>
    <Input label="Campaign title" name="title" value={campaign?.title}/>
    <label className="block text-sm font-medium">{t("Campaign type")}<select className={field} name="fee_type" defaultValue={campaign?.fee_type ?? 'general'}><option value="general">{t("General")}</option><option value="welfare">{t("Welfare (no platform fee)")}</option><option value="medical">{t("Medical (no platform fee)")}</option><option value="funeral">{t("Funeral (no platform fee)")}</option></select></label>
    <label className="block text-sm font-medium">{t("Description")}<textarea className={field} name="description" maxLength={2000} defaultValue={campaign?.description ?? ''}/></label>
    <div className="grid gap-3 sm:grid-cols-2"><Input label="Target (TZS)" name="target" type="number" min={1} required={false} value={campaign?.target_minor ?? undefined}/><Input label="Fixed donation (optional)" name="fixed" type="number" min={1} required={false} value={campaign?.fixed_amount_minor ?? undefined}/></div>
    <Input label="Campaign deadline (EAT, optional)" name="deadline" type="datetime-local" required={false} value={toLocal(campaign?.deadline ?? undefined)}/>
    <label className="flex items-center gap-2 text-sm"><input name="anonymous" type="checkbox" defaultChecked={campaign?.allow_anonymous ?? false}/> {t("Allow anonymous contributions")}</label>
  </>;
}
function campaignValues(data:FormData) {
  return {title:value(data,'title'), fee_type:value(data,'fee_type'), description:optional(data,'description'), target_minor:optional(data,'target'), fixed_amount_minor:optional(data,'fixed'), deadline:value(data,'deadline') ? cutoff(data,'deadline') : null, allow_anonymous:data.has('anonymous')};
}

function EventFields({event}: {event?:Event}) {
  const {t} = useText();
  return <>
    <Input name="title" label="Event title" value={event?.title} />
    <label className="block text-sm font-medium">{t("Event type")}<select className={field} name="fee_type" defaultValue={event?.fee_type ?? 'general'}><option value="general">{t("General")}</option><option value="academic">{t("Academic")}</option><option value="social">{t("Social")}</option><option value="sport">{t("Sport")}</option><option value="fundraising">{t("Fundraising")}</option></select></label>
    <Input name="venue" label="Venue" required={false} value={event?.venue} />
    <label className="block text-sm font-medium">{t("Description")}<textarea className={field} name="description" maxLength={2000} defaultValue={event?.description} /></label>
    <div className="grid gap-3 sm:grid-cols-2"><Input name="starts_at" label="Start (Dar es Salaam time)" type="datetime-local" value={toLocal(event?.starts_at)} /><Input name="ends_at" label="End (Dar es Salaam time)" type="datetime-local" value={toLocal(event?.ends_at)} /></div>
    <Input name="capacity" label="Capacity" type="number" min={1} required={false} value={event?.capacity} />
    <label className="block text-sm font-medium">{t("Visibility")}<select className={field} name="visibility" defaultValue={event?.visibility ?? 'public'}><option value="public">{t("Public listing")}</option><option value="restricted">{t("Organization only")}</option><option value="private">{t("Private draft workspace")}</option></select></label>
    {(!event || event.status === 'draft') && <label className="flex items-center gap-2 text-sm"><input name="guest_setting" type="hidden" value="1"/><input name="allow_guests" type="checkbox" defaultChecked={event?.allow_guests ?? false}/> {t("Allow verified guests to buy tickets (public events only)")}</label>}
    {event?.status !== 'draft' && event?.allow_guests && <p className="text-sm">{t("Verified guests can buy tickets")}</p>}
  </>;
}
function eventValues(data:FormData) {
  return {...(data.has('guest_setting') ? {allow_guests:data.has('allow_guests')} : {}), title:value(data,'title'), fee_type:value(data,'fee_type'), venue:optional(data,'venue'), description:optional(data,'description'), capacity:optional(data,'capacity'), starts_at:cutoff(data,'starts_at'), ends_at:cutoff(data,'ends_at'), visibility:value(data,'visibility')};
}
function SalesWindowFields({start, end}: {start?:string;end?:string}) {
  return <div className="grid gap-3 sm:grid-cols-2">
    <Input name="sales_start" label="Sales open (EAT, optional)" type="datetime-local" required={false} value={toLocal(start)}/>
    <Input name="sales_end" label="Sales close (EAT, optional)" type="datetime-local" required={false} value={toLocal(end)}/>
  </div>;
}
function EventEditor({event, moderation, venueLayouts}: {event:Event; moderation:boolean; venueLayouts:VenueLayout[]}) {
  const {t, status} = useText();
  return <details className="rounded-xl border border-slate-200 p-4"><summary className="cursor-pointer font-semibold">{event.title} · {status(event.status)}</summary>
    <div className="my-3 space-y-3">
      {event.cover_available && <img className="max-h-40 rounded-lg object-cover" src={`/events/${event.id}/cover`} alt="" />}
      {event.status === 'draft' && <TaskForm label="Upload cover image" onSubmit={async data => {
        const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
        const response = await fetch(`/api/events/${event.id}/cover`, {method:'POST', headers:{Accept:'application/json','X-CSRF-TOKEN':token},body:data});
        if (!response.ok) { const body = await response.json().catch(() => ({})); throw new Error(body.message || 'Cover upload failed.'); }
        router.reload(); return 'Cover image updated.';
      }}><label className="block text-sm">{t("JPEG, PNG or WebP, up to 2 MB")}<input type="file" required name="cover" accept="image/jpeg,image/png,image/webp" className={field}/></label></TaskForm>}
    </div>
    <div className="mt-3 grid gap-6 lg:grid-cols-2">
      <TaskForm label="Save event details" reset={false} onSubmit={data => save(`/api/events/${event.id}`, eventValues(data), 'Event saved.', 'PATCH')}><EventFields event={event} /></TaskForm>
      <div className="space-y-4"><h3 className="font-semibold">{t("Ticket categories")}</h3>
        {event.ticket_categories?.map(category => <div key={category.id} className="text-sm">
          <p>{category.name} · {money(category.price_minor,category.currency)} · {t("{sold}/{total} sold", undefined, {sold:category.sold,total:category.inventory})}</p>
          <p>{t('{start} to {end}', undefined, {start:category.sales_start ? dateInDar(category.sales_start) : t('Opens on publication'),end:category.sales_end ? dateInDar(category.sales_end) : t('event close')})}</p>
          {event.status === 'draft' && <details><summary className="cursor-pointer">{t("Edit sales window")}</summary>
            <TaskForm label="Save sales window" reset={false} onSubmit={data => save(`/api/events/${event.id}/ticket-categories/${category.id}/sales-window`, salesWindow(data), 'Sales window saved.', 'PATCH')}>
              <SalesWindowFields start={category.sales_start} end={category.sales_end}/>
            </TaskForm>
          </details>}
        </div>)}
        <TaskForm label="Add ticket category" onSubmit={data => save(`/api/events/${event.id}/ticket-categories`, {name:value(data,'name'), price_minor:number(data,'price_minor'), inventory:number(data,'inventory'), per_order_limit:number(data,'per_order_limit'), ...salesWindow(data)}, 'Category added.')}>
          <Input name="name" label="Category name" /><Input name="price_minor" label="Price (TZS)" type="number" min={0}/><Input name="inventory" label="Inventory" type="number" min={1}/><Input name="per_order_limit" label="Limit per order" type="number" min={1} value={4}/><SalesWindowFields />
        </TaskForm>
        <details><summary className="cursor-pointer text-sm font-semibold">{t("Manage ticket promo codes")}</summary>
          <TaskForm label="Create promo code" onSubmit={data => save(`/api/events/${event.id}/promotions`, {
            operation:'create',code:value(data,'code'),basis_points:number(data,'basis_points'),max_orders:number(data,'max_orders'),
            starts_at:cutoff(data,'starts_at'),expires_at:cutoff(data,'expires_at'),
          }, 'Promo code created.')}>
            <Input name="code" label="Promo code"/><Input name="basis_points" label="Discount (100 basis points = 1%)" type="number" min={1}/>
            <Input name="max_orders" label="Maximum orders" type="number" min={1}/>
            <Input name="starts_at" label="Starts (EAT)" type="datetime-local"/><Input name="expires_at" label="Expires (EAT)" type="datetime-local"/>
          </TaskForm>
          <TaskForm label="Disable promo code" onSubmit={data => save(`/api/events/${event.id}/promotions`, {operation:'disable',code:value(data,'code')}, 'Promo code disabled.')}>
            <Input name="code" label="Code to disable"/>
          </TaskForm>
        </details>
        {Number(event.event_seats_count ?? 0) > 0 && <p className="text-sm">{t("{count} assigned seats", undefined, {count:event.event_seats_count ?? 0})}</p>}
        {event.status === 'draft' && !event.event_seats_count && <details><summary className="cursor-pointer text-sm font-semibold">{t("Add optional assigned seating")}</summary><TaskForm label="Create numbered seats" onSubmit={data => save(`/api/events/${event.id}/seating`, {count:number(data,'count'), ...(value(data,'seats_per_row') ? {seats_per_row:number(data,'seats_per_row')} : {})}, 'Seating layout created.')}><Input name="count" label="Number of seats (up to 200)" type="number" min={1}/><Input name="seats_per_row" label="Seats per row (optional)" type="number" min={1} required={false}/></TaskForm>
          {venueLayouts.length > 0 && <TaskForm label="Reuse a seating layout" onSubmit={data => save(`/api/events/${event.id}/seating`, {layout_id:number(data,'layout_id')}, 'Seating layout assigned.')}><label className="block text-sm font-medium">{t("Saved venue layout")}<select name="layout_id" className={field} required defaultValue=""><option value="">{t("Select a layout")}</option>{venueLayouts.map(layout => <option key={layout.id} value={layout.id}>{layout.name} · {layout.venue}</option>)}</select></label></TaskForm>}
        </details>}
        {event.status === 'draft' && <TaskForm label={moderation ? "Submit for review" : "Publish event"} onSubmit={() => save(`/api/events/${event.id}/publish`, {}, moderation ? "Sent for independent review." : "Event published.")} />}
        {['published','registration_open'].includes(event.status) && event.starts_at && event.ends_at && Date.parse(event.starts_at) <= Date.now() && Date.parse(event.ends_at) > Date.now() && <TaskForm label="Mark event as ongoing" onSubmit={() => save(`/api/events/${event.id}/lifecycle`, {action:'start'}, 'Event marked as ongoing.')} />}
        {['published','registration_open','ongoing'].includes(event.status) && <TaskForm label="Close ticket sales" onSubmit={() => save(`/api/events/${event.id}/lifecycle`, {action:'close_registration'}, 'Ticket sales closed. Valid tickets can still be checked in.')} />}
        {['draft','published','registration_open','closed'].includes(event.status) && event.starts_at && Date.parse(event.starts_at) > Date.now() && <TaskForm label="Change event status" onSubmit={data => save(`/api/events/${event.id}/lifecycle`, {action:value(data,'action'),reason:value(data,'reason')}, 'Event status updated.')}>
          <label className="block text-sm">{t("Action")}<select name="action" className={field}><option value="postpone">{t("Postpone")}</option><option value="cancel">{t("Cancel")}</option></select></label>
          <Input name="reason" label="Reason" />
        </TaskForm>}
        {event.status === 'postponed' && <TaskForm label="Set new dates and return to draft" onSubmit={data => save(`/api/events/${event.id}/lifecycle`, {action:'reschedule',starts_at:cutoff(data,'starts_at'),ends_at:cutoff(data,'ends_at')}, 'New dates saved. Publish or submit the draft again.')}>
          <Input name="starts_at" label="New start (Dar es Salaam)" type="datetime-local"/><Input name="ends_at" label="New end (Dar es Salaam)" type="datetime-local"/>
        </TaskForm>}
        {event.ends_at && Date.parse(event.ends_at) < Date.now() && ['published','registration_open','ongoing','closed'].includes(event.status) &&
          <details><summary className="cursor-pointer text-sm font-semibold">{t("Close this event")}</summary>
            <TaskForm label="Complete event" onSubmit={data => save(`/api/events/${event.id}/complete`, {certificates:data.has('certificates')}, 'Event completed.')}>
              <label className="flex items-center gap-2 text-sm"><input type="checkbox" name="certificates"/> {t("Enable certificates for checked-in attendees")}</label>
            </TaskForm>
          </details>}
        {['published','registration_open','ongoing','closed','completed'].includes(event.status) && event.visibility !== 'private' &&
          <TaskForm label="Post member announcement" onSubmit={data => save(`/api/events/${event.id}/announcements`, {title:value(data,'title'),body:value(data,'body')}, 'Announcement posted for active organization members.')}>
            <Input name="title" label="Announcement title" /><label className="block text-sm">{t("Message")}<textarea name="body" className={field} required maxLength={3000} /></label>
          </TaskForm>}
        {event.status === 'completed' && !!event.attendance_certificates && <TaskForm label="Revoke certificate" onSubmit={data => save(`/api/events/${event.id}/certificates/${encodeURIComponent(value(data,'code'))}`, {}, 'Certificate revoked.', 'DELETE')}>
          <Input label="Certificate code shown on the certificate" name="code"/>
        </TaskForm>}
      </div>
    </div>
  </details>;
}

type OfflineManifest = { fingerprints:string[]; expires:number; grant:string };
type QueuedScan = {id:string; public_id:string; token:string; gate:string|null; scanned_unix:number; fingerprint:string};
type OfflineState = {event:number; manifest:OfflineManifest; queue:QueuedScan[]};

function Scanner({events}: {events:Event[]}) {
  const {t, status} = useText();
  const [video, setVideo] = useState(false);
  const [detected, setDetected] = useState('');
  const [cameraError, setCameraError] = useState('');
  const [offline, setOffline] = useState<OfflineState>();
  const [offlineMessage, setOfflineMessage] = useState('');
  const [offlineBusy, setOfflineBusy] = useState(false);
  useEffect(() => {
    if (!offline?.queue.length) return;
    const preventLoss = (event:BeforeUnloadEvent) => { event.preventDefault(); event.returnValue = ''; };
    window.addEventListener('beforeunload', preventLoss);
    return () => window.removeEventListener('beforeunload', preventLoss);
  }, [offline?.queue.length]);
  async function prepareOffline(event:number) {
    if (offline?.queue.length) throw new Error('Sync the queued scans before preparing another event.');
    const response = await fetch(`/api/events/${event}/offline-checkin`, {headers:{Accept:'application/json'}, cache:'no-store'});
    if (!response.ok) throw new Error('This event cannot be prepared for offline scanning.');
    const manifest = await response.json() as OfflineManifest;
    setOffline({event, manifest, queue:[]});
    return 'Offline scan list loaded. Keep this tab open.';
  }
  async function syncOffline() {
    if (!offline?.queue.length || offlineBusy) return;
    setOfflineBusy(true);
    try {
      const queue = offline.queue.slice(0,25);
      const {receipts} = await write<{receipts:{id:string;result:string}[]}>(`/api/events/${offline.event}/offline-checkin`, {
        grant:offline.manifest.grant,
        scans:queue.map(({fingerprint: _fingerprint,...scan}) => scan),
      });
      const received = new Set(receipts.map(receipt => receipt.id));
      setOffline({...offline,queue:offline.queue.filter(scan => !received.has(scan.id)),
        manifest:{...offline.manifest,fingerprints:offline.manifest.fingerprints.filter(item => !queue.some(scan=>scan.fingerprint===item && received.has(scan.id)))}});
      const rejected = receipts.filter(receipt=>receipt.result!=='valid');
      const result = t('Server accepted {accepted}/{total}.', undefined, {accepted:receipts.length-rejected.length,total:receipts.length});
      const details = rejected.length ? t('Review {count} conflicts: {results}.', undefined, {count:rejected.length,results:rejected.map(item=>status(item.result)).join(', ')}) : t('No conflicts in this batch.');
      setOfflineMessage(result + ' ' + details);
    } catch(error) { setOfflineMessage(error instanceof Error ? error.message : 'Sync failed. Queued scans were kept.'); }
    finally { setOfflineBusy(false); }
  }
  async function readFile(image:File) {
    setCameraError(''); setDetected('');
    const Detector = (window as unknown as {BarcodeDetector?:new (opts:{formats:string[]}) => {detect(source:ImageBitmap):Promise<{rawValue:string}[]>}}).BarcodeDetector;
    if (!Detector) { setCameraError('Photo scanning is unavailable here. Paste the code from the ticket instead.'); return; }
    let photo:ImageBitmap|undefined;
    try {
      photo = await createImageBitmap(image);
      const result = await new Detector({formats:['qr_code']}).detect(photo);
      if (!result.length) setCameraError('No QR code found. Try a clearer image or paste the ticket code.');
      else setDetected(result[0].rawValue);
    } catch { setCameraError('Could not read that image. Paste the ticket code instead.'); } finally { photo?.close(); }
  }
  return <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("Gate check-in")}</h2>
    <p className="mb-3 text-sm text-slate-600">{t("Use the full code from the attendee’s ticket. An offline result is provisional until synced; a ticket could already have been used at another gate.")}</p>
    {events.length > 0 && <p className="mb-3 text-sm"><a className="underline" href={`/scanner/index.html?event=${events[0].id}`}>{t("Open installable offline scanner")}</a> · {t('Choose another event by ID if needed: {events}.', undefined, {events:events.map(event=>`${event.title} (#${event.id})`).join(', ')})}</p>}
    {!events.length ? <p>{t("No events ready for check-in.")}</p> : <TaskForm label="Validate ticket" reset={false} onSubmit={async data => {
      const event = number(data,'event');
      if (offlineBusy) throw new Error('Wait for the sync to finish.');
      const code = value(data,'code');
      const parts = /^v1\.([A-Za-z0-9-]+)\.[0-9a-f]{64}$/.exec(code);
      if (!parts) throw new Error('Paste a complete UniPass ticket code.');
      if (data.has('offline')) {
        const scanned_unix = Math.floor(Date.now()/1000);
        if (!offline || offline.event !== event || scanned_unix > offline.manifest.expires) throw new Error('Prepare this event online before scanning offline.');
        if (!crypto.subtle || !crypto.randomUUID) throw new Error('Offline scanning requires a secure browser.');
        if (offline.queue.length >= 100) throw new Error('Sync the queued scans before continuing.');
        const digest = await crypto.subtle.digest('SHA-256',new TextEncoder().encode(code));
        const fingerprint = Array.from(new Uint8Array(digest),byte=>byte.toString(16).padStart(2,'0')).join('');
        if (!offline.manifest.fingerprints.includes(fingerprint)) throw new Error('Ticket was not valid in the offline list.');
        if (offline.queue.some(scan=>scan.fingerprint===fingerprint)) throw new Error('Already scanned in this tab.');
        setOffline({...offline,queue:[...offline.queue,{id:crypto.randomUUID(),public_id:parts[1],token:code,gate:optional(data,'gate'),scanned_unix,fingerprint}]});
        setDetected('');
        return 'Provisional match. Scan queued for server verification.';
      }
      const {result} = await write<{result:string}>(`/api/events/${number(data,'event')}/scan`, {public_id:parts[1], token:code, gate:optional(data,'gate')});
      setDetected('');
      if (result !== 'valid') throw new Error(result === 'already_used' ? 'Already checked in. Do not admit a second time.' : t('Not accepted: {result}.', undefined, {result:status(result)}));
      return 'Valid. Attendance recorded.';
    }}>
      <div><label htmlFor="checkin-event" className="block text-sm font-medium">{t("Event")}</label><select id="checkin-event" name="event" className={field}>{events.filter(event => event.status !== 'draft').map(event => <option key={event.id} value={event.id}>{event.title}</option>)}</select></div>
      <Input label="Gate (optional)" name="gate" required={false}/>
      <label className="block text-sm font-medium">{t("Ticket code")}<textarea name="code" className={field} value={detected} onChange={event => setDetected(event.target.value)} /></label>
      <label className="block text-sm"><input type="checkbox" name="offline"/> {t("Use the prepared offline list")}</label>
      <button type="button" className="text-sm font-semibold text-teal-800 underline" onClick={() => setVideo(!video)}>{t(video ? 'Hide image picker' : 'Scan from a photo')}</button>
      {video && <><input aria-label={t("Photo of ticket QR")} className={field} type="file" accept="image/*" capture="environment" onChange={event => { const file = event.target.files?.[0]; if (file) void readFile(file); }} />{cameraError && <p role="alert" className="text-sm text-red-700">{t(cameraError)}</p>}</>}
    </TaskForm>}
    {events.length > 0 && <div className="mt-4 space-y-3">
      <TaskForm label="Prepare offline list" onSubmit={data => prepareOffline(number(data,'event'))}>
        <label className="block text-sm">{t("Event to prepare")}<select name="event" className={field}>{events.map(event=><option key={event.id} value={event.id}>{event.title}</option>)}</select></label>
      </TaskForm>
      {offline && <p className="text-sm">{t('{count} queued. Keep this tab open until synced.', undefined, {count:offline.queue.length})}</p>}
      {Boolean(offline?.queue.length) && <button type="button" className="text-sm font-semibold text-teal-800 underline" disabled={offlineBusy} onClick={()=>void syncOffline()}>{t("Sync queued scans")}</button>}
      {offlineMessage && <p role="status" className="text-sm">{t(offlineMessage)}</p>}
    </div>}
  </section>;
}

export default function Workspace({user, organization, brand, canEditBrand, marketplace, eventModeration = false, eventReviews = [], campaignReviews = [], abilities, events, venueLayouts = [], campaigns, expenses, refunds, latePayments = [], ledger, handovers, successors, verifications}:Props) {
  const {t, status} = useText();
  const id = organization.id;
  return <PortalLayout name={user.name}><Head title={organization.name}/>
    <Link className="text-sm font-semibold text-teal-800" href="/dashboard">{t("← My portal")}</Link>
    <h1 className="mb-2 mt-3 text-3xl font-bold">{organization.name}</h1>
    {brand && <div className="mb-2"><OrganizationBrand brand={brand}/></div>}
    <p className="mb-6 text-slate-600">{t("Organization workspace · sandbox transactions only")}</p>
    <div className="space-y-6">
      {canEditBrand && <section className={panel}><h2 className="font-semibold">{t('Organization branding')}</h2>
        <p className="my-2 text-sm">{t('This label and color appear on your public event cards. They do not rename the organization.')}</p>
        <TaskForm label="Save branding" onSubmit={data => save(`/workspaces/${id}/branding`, {public_label:optional(data,'public_label'),palette:value(data,'palette')},'Branding saved.','PATCH')} reset={false}>
          <label className="block text-sm font-medium">{t('Public label (optional)')}<input name="public_label" maxLength={80} defaultValue={brand?.label !== organization.name ? brand?.label : ''} className={field}/></label>
          <label className="block text-sm font-medium">{t('Brand color')}<select className={field} name="palette" defaultValue={brand?.palette ?? 'teal'}><option value="teal">{t('Teal')}</option><option value="navy">{t('Navy')}</option><option value="plum">{t('Plum')}</option></select></label>
        </TaskForm>
      </section>}
      {marketplace && <section className={panel}><Link className="font-semibold text-teal-800 underline" href={'/workspaces/'+id+'/marketplace'}>{t("Open campus marketplace")}</Link></section>}
      {abilities.staff && <section className={panel}><Link className="font-semibold text-teal-800 underline" href={`/workspaces/${id}/staff`}>{t("Manage staff access and leadership terms")}</Link></section>}
      {abilities.staff && ['university', 'college'].includes(organization.type ?? '') && <section className={panel}><Link className="font-semibold text-teal-800 underline" href={`/workspaces/${id}/institution-billing`}>{t("Institution plan billing")}</Link></section>}
      {(abilities.events || abilities.finance) && <section className={panel}><Link className="font-semibold text-teal-800 underline" href={`/workspaces/${id}/reports`}>{t("View reports and exports")}</Link><Link className="ml-5 font-semibold text-teal-800 underline" href={`/workspaces/${id}/analytics`}>{t("Event analytics")}</Link></section>}
      {abilities.events && <section className={panel}><h2 className="mb-4 text-xl font-bold">{t("Events")}</h2>
        <details className="mb-5 rounded-xl bg-slate-50 p-4"><summary className="cursor-pointer font-semibold">{t("Create an event")}</summary><div className="mt-4"><TaskForm label="Create draft" onSubmit={data => { const slug = value(data,'slug'); return save('/api/events', {...eventValues(data), slug, organization_id:id}, 'Draft created.'); }}>
          <EventFields/><Input name="slug" label="Short URL name (example: campus-night)"/>
        </TaskForm></div></details>
        <div className="space-y-3">{events.map(event => <EventEditor venueLayouts={venueLayouts} key={event.id} moderation={eventModeration} event={event}/>)}</div>
      </section>}
      {abilities.scan && <Scanner events={events.filter(event => ['published','registration_open','ongoing'].includes(event.status))}/>}
      {abilities.campaigns && <section className={panel}><h2 className="mb-4 text-xl font-bold">{t("Contribution campaigns")}</h2>
        <TaskForm label="Create campaign draft" onSubmit={data => save('/api/campaigns', {...campaignValues(data), organization_id:id}, 'Campaign drafted.')}><CampaignFields/></TaskForm>
        <div className="mt-4 space-y-3">{campaigns.map(campaign => <div key={campaign.id} className="space-y-3 rounded-lg border border-slate-200 p-3"><p className="font-medium">{campaign.title} · {status(campaign.status)}</p>
          <dl className="grid grid-cols-2 gap-2 text-sm sm:grid-cols-5">
            <div><dt>{t("Net confirmed contributions")}</dt><dd className="font-semibold">{money(campaign.net_confirmed_minor,campaign.currency)}</dd></div>
            {campaign.accepts_contributions && <>
              <div><dt>{t("Unpaid past scheduled date")}</dt><dd className="font-semibold">{money(campaign.overdue_minor,campaign.currency)}</dd></div>
              <div><dt>{t("Unpaid and scheduled today")}</dt><dd className="font-semibold">{money(campaign.today_minor,campaign.currency)}</dd></div>
              <div><dt>{t("Unpaid future installments")}</dt><dd className="font-semibold">{money(campaign.upcoming_minor,campaign.currency)}</dd></div>
            </>}
            <div><dt>{t("Processing or under review")}</dt><dd className="font-semibold">{money(campaign.processing_minor,campaign.currency)}</dd></div>
          </dl>
          {campaign.accepts_contributions && <p className="text-xs text-slate-600">{t("Scheduled contributions are voluntary and do not count as money received.")}</p>}
          {campaign.deadline && <p className="text-sm">{t("Deadline: {date} EAT", undefined, {date:dateInDar(campaign.deadline)})}</p>}
          {campaign.fixed_amount_minor && ['published','closed'].includes(campaign.status) && <Link className="text-sm underline" href={`/workspaces/${id}/campaigns/${campaign.id}/participants`}>{t("Fixed campaign participation")}</Link>}
          {campaign.last_review_reason && <p className="text-sm">{t("Reviewer feedback: {reason}", undefined, {reason:campaign.last_review_reason})}</p>}
          {campaign.status === 'draft' && <details><summary className="cursor-pointer font-semibold">{t("Edit campaign draft")}</summary><div className="pt-3">
            <TaskForm label="Save campaign draft" reset={false} onSubmit={data => save(`/api/campaigns/${campaign.id}`, campaignValues(data), 'Campaign updated.', 'PATCH')}><CampaignFields campaign={campaign}/></TaskForm>
          </div></details>}
          {['draft','published','active'].includes(campaign.status) && <TaskForm label={campaign.status === 'draft' ? 'Submit campaign for approval' : 'Close campaign'} onSubmit={() => save(`/api/campaigns/${campaign.id}/${campaign.status === 'draft' ? 'publish' : 'close'}`, {}, campaign.status === 'draft' ? 'Campaign submitted for approval.' : 'Campaign updated.')}/>}</div>)}</div>
      </section>}
      {campaignReviews.length > 0 && <section className={panel}><h2 className="text-xl font-bold">{t("Campaigns awaiting approval")}</h2>
        {campaignReviews.map(campaign => <details key={campaign.id} className="my-3"><summary>{campaign.title}</summary>
          <div className="space-y-2 pt-2 text-sm">
            <p className="whitespace-pre-wrap">{campaign.description}</p>
            <p>{t("Campaign type")}: {t(({general:'General',welfare:'Welfare (no platform fee)',medical:'Medical (no platform fee)',funeral:'Funeral (no platform fee)'} as Record<string,string>)[campaign.fee_type] ?? campaign.fee_type)}</p>
            {campaign.deadline && <p>{t("Deadline: {date} EAT", undefined, {date:dateInDar(campaign.deadline)})}</p>}
            {campaign.target_minor != null && <p>{t("Target (TZS)")}: {money(campaign.target_minor,campaign.currency)}</p>}
            <p>{campaign.fixed_amount_minor != null ? money(campaign.fixed_amount_minor,campaign.currency) : t("Voluntary amount")}</p>
            <p>{campaign.allow_anonymous ? t("Anonymous contributions allowed") : t("Anonymous contributions not allowed")}</p>
            <TaskForm label="Record campaign decision" onSubmit={data => save(`/api/campaigns/${campaign.id}/review`, {decision:value(data,'decision'),reason:optional(data,'reason')}, 'Campaign decision recorded.')}>
              <div><label className="block text-sm font-medium" htmlFor={`campaign-review-${campaign.id}`}>{t("Decision")}</label><select id={`campaign-review-${campaign.id}`} name="decision" className={field}><option value="rejected">{t("Return to draft")}</option><option value="approved">{t("Approve and publish")}</option></select></div>
              <Input name="reason" label="Reason (required when returning to draft)" required={false}/>
            </TaskForm>
          </div>
        </details>)}
      </section>}
      {eventReviews.length > 0 && <section className={panel}><h2 className="text-xl font-bold">{t("Events awaiting approval")}</h2>
        {eventReviews.map(event => <details key={event.id} className="mb-3"><summary>{event.title}</summary>
          <p>{event.description}</p>{event.cover_available && <img src={`/events/${event.id}/cover`} className="max-h-40 rounded-lg" alt="" />}<p>{t("Visibility: {value}", undefined, {value:status(event.visibility ?? "private")})}</p>{event.allow_guests && <p>{t("Verified guests can buy tickets")}</p>}
          <TaskForm label="Record event decision" onSubmit={data => save(`/api/events/${event.id}/moderation`, {decision:value(data,'decision'),reason:optional(data,'reason')}, 'Event decision recorded.')}>
            <label className="block text-sm">{t("Decision")}<select name="decision" className={field}><option value="rejected">{t("Return to draft")}</option><option value="approved">{t("Approve and publish")}</option></select></label><Input name="reason" label="Reason (required when returning to draft)" required={false} />
          </TaskForm>
        </details>)}
      </section>}
      {abilities.finance && <section className={panel}><h2 className="text-xl font-bold">{t("Finance")}</h2><p className="mb-4 text-sm text-slate-600">{t("Sandbox ledger and expense decisions. No money is transferred.")}</p>
        {abilities.expense && <TaskForm label="Submit expense" onSubmit={data => save('/api/expenses',{organization_id:id,description:value(data,'description'),amount_minor:number(data,'amount')},'Expense submitted for two independent reviewers.')}>
          <Input label="Expense description" name="description" /><Input label="Amount (TZS)" name="amount" type="number" min={1}/>
        </TaskForm>}
        <div className="my-4 space-y-3">{expenses.length === 0 && <p className="text-sm text-slate-600">{t("No expense requests.")}</p>}{expenses.map(expense => <div key={expense.id} className="rounded-lg border border-slate-200 p-3"><p className="font-medium">{expense.description} · {money(expense.amount_minor,expense.currency)}</p><p className="mb-2 text-sm">{status(expense.status)}{expense.status === 'submitted' && Number(expense.required_approvals) === 2 && <span> · {t('Awaiting first review')}</span>}</p>
          {abilities.decide && ['submitted','pending_final_approval'].includes(expense.status) && !expense.already_reviewed && user.id !== Number(expense.created_by) && <TaskForm label="Record decision" onSubmit={data => save(`/api/expenses/${expense.id}/decision`,{decision:value(data,'decision'),note:optional(data,'note')},'Decision recorded.')}><label className="block text-sm">{t("Decision")}<select name="decision" className={field}><option value="approved">{t("Approve")}</option><option value="rejected">{t("Reject")}</option></select></label><Input label="Note (optional)" name="note" required={false}/></TaskForm>}</div>)}</div>
        {latePayments.length > 0 && <div className="my-4"><h3 className="mb-2 font-semibold">{t("Late sandbox payments")}</h3>
          {latePayments.map(payment => <details className="mb-3 rounded-lg border border-slate-200 p-3" key={payment.id}>
            <summary className="cursor-pointer">{t("Payment #{id}", undefined, {id:payment.id})} · {money(payment.amount_minor, payment.currency)}</summary>
            <TaskForm label="Request sandbox compensation" onSubmit={data => save(`/api/payments/${payment.id}/late-refund`, {reason:value(data,'reason')}, 'Sent for independent approval.')}>
              <Input name="reason" label="Reason for refund" />
            </TaskForm>
          </details>)}
        </div>}
        {abilities.refund && <div className="my-4"><h3 className="mb-2 font-semibold">{t("Refund decisions")}</h3>
          {!refunds.length && <p className="text-sm text-slate-600">{t("No refund requests for you to review.")}</p>}
          {refunds.map(refund => <details key={refund.id} className="mb-3 rounded-lg border border-slate-200 p-3">
            <summary className="cursor-pointer font-medium">{t(refund.payment_status === 'review_required' ? 'Late payment refund' : 'Refund')} #{refund.id} · {money(refund.amount_minor, refund.currency)}</summary>
            <div className="mt-2"><TaskForm label="Record refund decision" onSubmit={data => save(`/api/refunds/${refund.id}/decision`,{decision:value(data,'decision')},'Refund decision recorded.')}>
              <label className="block text-sm">{t("Refund decision")}<select name="decision" className={field}><option value="rejected">{t("Reject")}</option><option value="approved">{t(refund.payment_status === 'review_required' ? 'Approve without ledger reversal' : 'Approve and record reversal')}</option></select></label>
            </TaskForm></div>
          </details>)}
        </div>}
        <h3 className="font-semibold">{t("Recent ledger entries")}</h3>{!ledger.length && <p className="text-sm text-slate-600">{t("No ledger entries.")}</p>}
        <ul className="divide-y divide-slate-200">{ledger.map(entry => <li key={entry.id} className="py-2 text-sm"><strong>{entry.name}</strong> · {status(entry.direction)} {money(entry.amount_minor,entry.currency)}<div>{entry.description} · {dateInDar(entry.posted_at.includes('T') ? entry.posted_at : entry.posted_at.replace(' ','T')+'Z')}</div></li>)}</ul>
      </section>}
      <section className={panel}><Link href={`/workspaces/${id}/leadership`} className="font-semibold text-teal-800 underline">{t("Formal leadership handovers")}</Link></section>
      {(abilities.handover || handovers.length > 0) && <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("Leadership handover")}</h2>
        <p className="mb-3 text-sm text-slate-600">{t("Record handover notes for the successor. Access is granted separately.")}</p>
        {abilities.handover && (successors.length ? <TaskForm label="Send handover request" onSubmit={data => save('/api/handovers',{organization_id:id,to_user_id:number(data,'successor'),payload:{note:value(data,'note')}},'Handover requested.')}><label className="block text-sm">{t("Successor")}<select name="successor" className={field}>{successors.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label><Input label="Handover notes" name="note"/></TaskForm> : <p>{t("Add an active successor before creating a handover.")}</p>)}
        {handovers.map(item => <div key={item.id} className="mt-3 rounded-lg border border-slate-200 p-3"><p>{item.payload?.note || t('Handover')} · {status(item.status)}</p>{item.status === 'pending' && Number(item.to_user_id) === user.id && <TaskForm label="Accept handover" onSubmit={() => save(`/api/handovers/${item.id}/accept`,{},'Handover accepted.')}/>}</div>)}
      </section>}
      {abilities.review && <section className={panel}><h2 className="mb-3 text-xl font-bold">{t("Student membership requests")}</h2>
        <p className="mb-3 text-sm text-slate-600">{t("Check each registration number against your institution’s authorized records before approving.")}</p>
        {verifications.length === 0 && <p>{t("No pending requests.")}</p>}
        {verifications.map(item => <div key={item.id} className="mt-3 rounded-lg border border-slate-200 p-3"><p className="mb-2 font-semibold">{item.name} · {item.student_number}</p>
          <TaskForm label="Save decision" onSubmit={data => save(`/api/student-verifications/${item.id}/review`,{status:value(data,'status'),review_note:optional(data,'note')},'Decision recorded.')}><label className="block text-sm">{t("Decision")}<select name="status" className={field}><option value="rejected">{t("Reject")}</option><option value="approved">{t("Approve")}</option></select></label><Input label="Note (optional)" name="note" required={false}/></TaskForm>
        </div>)}</section>}
      {!Object.values(abilities).some(Boolean) && handovers.length === 0 && <p className={panel}>{t("You’re a member of this workspace. Staff tools are available only after a role is assigned.")}</p>}
    </div>
  </PortalLayout>;
}
