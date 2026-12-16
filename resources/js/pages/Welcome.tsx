import {useText, LanguageSwitcher} from '../i18n';
import { useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Buy, Contribute, type Category, type Campaign } from '../components/Checkout';
import OrganizationBrand, {type Brand} from '../components/OrganizationBrand';
import { dateInDar, money } from '../http';
import type { FeeRule } from '../fees';

export type ListedEvent = { id:number; title:string; description?:string; venue?:string; starts_at:string; status:string; assigned_seating?:boolean; allow_guests?:boolean; organization_brand?:Brand; ticket_access?:"member"|"guest"|"verify"|"unavailable"; cover_available?:boolean; checkout_fee?:FeeRule; ticket_categories?:Category[] };

function EventAnnouncements({id}: {id:number}) {
  const {t} = useText();
  const [items,setItems] = useState<{id:number;title:string;body:string}[]>();
  const [message,setMessage] = useState('');
  async function load() {
    setMessage(t('Loading announcements…'));
    try {
      const response = await fetch(`/api/events/${id}/announcements`, {headers:{Accept:'application/json'},cache:'no-store'});
      if (!response.ok) { setMessage(t('Announcements are available to active organization members.')); return; }
      const {announcements} = await response.json();
      setItems(announcements); setMessage(announcements.length ? '' : t('No announcements yet.'));
    } catch { setMessage(t('Could not load announcements. Please try again.')); }
  }
  return <div className="mt-2"><button type="button" className="text-sm font-semibold text-teal-800 underline" onClick={() => void load()}>{t('View member announcements')}</button>
    {message && <p role="status" className="text-sm">{message}</p>}
    {items?.map(item => <article key={item.id} className="mt-2 text-sm"><h4 className="font-semibold">{item.title}</h4><p className="whitespace-pre-wrap">{item.body}</p></article>)}
  </div>;
}

export function EventCard({ event, signedIn }: {event:ListedEvent;signedIn:boolean}) {
  const {t,status} = useText();
  const admission = event.ticket_access ?? "member";
  return <article className="rounded-2xl border border-slate-200 bg-white p-5 text-slate-900 shadow-sm">
    {event.cover_available && <img src={`/events/${event.id}/cover`} loading="lazy" alt="" className="mb-3 max-h-48 w-full rounded-xl object-cover"/>}
    <p className="text-xs font-semibold uppercase tracking-widest text-teal-800">{status(event.status)}</p>
    {event.organization_brand && <div className="mt-2"><OrganizationBrand brand={event.organization_brand}/></div>}
    <h3 className="mt-2 text-xl font-bold">{event.title}</h3>
    <p className="my-2 text-sm text-slate-600">{event.venue || t('Campus')} · {dateInDar(event.starts_at)}</p>
    {event.allow_guests && <p className="mb-2 text-sm font-medium text-teal-800">{t('Verified guests can buy tickets')}</p>}
    {event.description && <p className="mb-3 text-sm text-slate-700">{event.description}</p>}
    <div className="space-y-3">{event.ticket_categories?.map(category => <Buy access={admission} key={category.id} category={category} signedIn={signedIn} rule={event.checkout_fee} seatedEvent={event.assigned_seating ? event.id : undefined}/>)}</div>
    {signedIn && admission === "member" && <EventAnnouncements id={event.id} />}
    {!event.ticket_categories?.length && <p className="text-sm text-slate-600">{t('No tickets listed yet.')}</p>}
  </article>;
}

export default function Welcome({ tagline, events = [], campaigns = [], signedIn, sandboxAutoEnabled = false }: {tagline:string; events:ListedEvent[]; campaigns:Campaign[]; signedIn:boolean; sandboxAutoEnabled?:boolean}) {
  const {t} = useText();
  return <><Head title={t('Campus events and tickets')} />
    <div className="min-h-screen bg-slate-50 text-slate-900">
      <header className="bg-slate-950 text-white"><div className="mx-auto max-w-6xl px-5 pb-14 pt-6 sm:px-8 sm:pb-20">
        <nav aria-label={t('Main navigation')} className="flex flex-wrap items-center justify-between gap-3">
          <Link href="/" className="text-2xl font-extrabold tracking-tight text-teal-300">UniPass</Link>
          <div className="flex flex-wrap items-center gap-3 text-sm"><LanguageSwitcher/><a href="#events" className="hover:underline">{t('Events')}</a><a href="#campaigns" className="hover:underline">{t('Campus causes')}</a><Link href={signedIn ? '/dashboard' : '/login'} className="rounded-xl bg-teal-300 px-4 py-2 font-semibold text-slate-950">{signedIn ? t('My portal') : t('Sign in')}</Link></div>
        </nav>
        <div className="mt-12 max-w-3xl sm:mt-20"><p className="text-xs font-semibold uppercase tracking-[.23em] text-teal-200">UDSM · CoICT</p>
          <h1 className="my-4 text-4xl font-bold tracking-tight sm:text-6xl">{t('Campus events, tickets and causes in one place.')}</h1>
          <p className="max-w-xl text-base text-slate-300 sm:text-lg">{t('campus.tagline',tagline)}. {t('campus.subtitle','Discover campus events, keep your tickets handy and support student-led campaigns.')}</p>
          <a href="#events" className="mt-6 inline-block rounded-xl bg-white px-5 py-3 font-semibold text-slate-950">{t('Explore events')}</a>
        </div>
      </div></header>
      <main className="mx-auto max-w-6xl space-y-12 px-5 py-10 sm:px-8">
        <p className="rounded-xl border border-teal-200 bg-teal-50 p-3 text-sm text-teal-950">{t('Development pilot · Sandbox checkout does not charge real money.')}</p>
        <section id="events"><h2 className="mb-4 text-2xl font-bold">{t('Upcoming events')}</h2>
          {events.length === 0 ? <p>{t('No public events yet.')}</p> : <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">{events.map(event => <EventCard key={event.id} event={event} signedIn={signedIn}/>)}</div>}
        </section>
        <section id="campaigns"><h2 className="mb-4 text-2xl font-bold">{t('Campus causes')}</h2>
          {campaigns.length === 0 ? <p>{t('No campaigns accepting contributions.')}</p> : <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">{campaigns.map(campaign => <article key={campaign.id} className="space-y-3 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><h3 className="text-xl font-bold">{campaign.title}</h3><p className="text-sm text-slate-600">{campaign.description}</p>
            <p className="text-sm font-semibold">{campaign.target_minor
              ? t('campaign.target','{amount} raised of {target}',{amount:money(campaign.raised_minor,campaign.currency),target:money(campaign.target_minor,campaign.currency)})
              : t('campaign.raised','{amount} raised',{amount:money(campaign.raised_minor,campaign.currency)})}</p>
            <Contribute campaign={campaign} signedIn={signedIn} sandboxAutoEnabled={sandboxAutoEnabled}/>
          </article>)}</div>}
        </section>
      </main>
      <footer className="border-t border-slate-200 px-6 py-5 text-center text-sm text-slate-600">{t('UniPass · CoICT campus pilot')}</footer>
    </div>
  </>;
}
