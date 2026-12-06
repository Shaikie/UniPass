import React from 'react';
import { Head, Link } from '@inertiajs/react';

type Event = { id:number; title:string; venue?:string; starts_at:string; status:string; ticket_categories?: { id:number; name:string; price_minor:number }[] };
type Campaign = { id:number; title:string; description?:string; target_minor?:number; raised_minor?:number };

export default function Welcome({ tagline, events = [], campaigns = [] }: { tagline:string; events:Event[]; campaigns:Campaign[] }) {
  const money = (n:number|undefined) => `${(n ?? 0).toLocaleString()} TZS`;
  return <>
    <Head title="UniPass" />
    <main className="min-h-screen bg-slate-950 text-white">
      <section className="mx-auto max-w-6xl px-6 py-16">
        <div className="flex items-center justify-between"><span className="text-xl font-bold text-cyan-300">UniPass</span><Link href="/dashboard" className="rounded-lg border border-slate-700 px-4 py-2 text-sm">My portal</Link></div>
        <div className="mt-20 max-w-3xl"><p className="text-sm uppercase tracking-[.3em] text-cyan-300">CoICT · University of Dar es Salaam</p><h1 className="mt-5 text-5xl font-bold tracking-tight md:text-7xl">One Campus.<br/><span className="text-cyan-300">Endless Possibilities.</span></h1><p className="mt-6 max-w-xl text-lg text-slate-300">{tagline}. Discover events, secure your digital ticket, and support the causes that move your campus.</p></div>
      </section>
      <section className="mx-auto max-w-6xl px-6 pb-20"><h2 className="mb-6 text-2xl font-semibold">Upcoming events</h2><div className="grid gap-5 md:grid-cols-3">{events.map(event => <article key={event.id} className="rounded-2xl border border-slate-800 bg-slate-900 p-5"><div className="text-xs uppercase text-cyan-300">{event.status.replace('_',' ')}</div><h3 className="mt-3 text-xl font-semibold">{event.title}</h3><p className="mt-2 text-sm text-slate-400">{event.venue || 'Campus'} · {new Date(event.starts_at).toLocaleString()}</p><div className="mt-5 space-y-2">{event.ticket_categories?.map(c => <div key={c.id} className="flex justify-between rounded-lg bg-slate-800 px-3 py-2 text-sm"><span>{c.name}</span><span>{money(c.price_minor)}</span></div>)}</div></article>)}</div>{events.length === 0 && <p className="text-slate-400">No public events yet.</p>}</section>
      <section className="mx-auto max-w-6xl px-6 pb-24"><h2 className="mb-6 text-2xl font-semibold">Campus causes</h2><div className="grid gap-5 md:grid-cols-3">{campaigns.map(c => <article key={c.id} className="rounded-2xl border border-slate-800 bg-slate-900 p-5"><h3 className="text-xl font-semibold">{c.title}</h3><p className="mt-2 text-sm text-slate-400">{c.description}</p><div className="mt-5 h-2 rounded bg-slate-800"><div className="h-2 rounded bg-cyan-300" style={{width:`${Math.min(100, ((c.raised_minor || 0)/(c.target_minor || 1))*100)}%`}} /></div><p className="mt-2 text-sm text-slate-300">{money(c.raised_minor)} raised</p></article>)}</div>{campaigns.length === 0 && <p className="text-slate-400">No public campaigns yet.</p>}</section>
    </main>
  </>;
}
