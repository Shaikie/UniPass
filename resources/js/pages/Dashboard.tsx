import React from 'react';
import { Head, Link } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';

type Order = { id: number; public_id: string; status: string; total_minor: number; currency: string; tickets?: { id: number }[] };
type Membership = { id: number; status: string; organization?: { name: string; type: string } };

export default function Dashboard({ user, orders = [], memberships = [] }: { user: { name: string }; orders?: Order[]; memberships?: Membership[] }) {
  const ticketCount = orders.reduce((sum, order) => sum + (order.tickets?.length ?? 0), 0);
  return <PortalLayout name={user.name}>
    <Head title="My portal" />
    <header className="mb-8"><p className="text-sm font-semibold uppercase tracking-widest text-teal-700">Student workspace</p><h1 className="mt-2 text-3xl font-bold tracking-tight sm:text-4xl">Welcome, {user.name}</h1><p className="mt-2 text-slate-600">Manage your campus experience in one place.</p></header>
    <div className="grid gap-4 sm:grid-cols-3">
      {[['Orders', orders.length], ['Tickets in orders', ticketCount], ['Active memberships', memberships.filter(m => m.status === 'active').length]].map(([label, value]) => <div key={label} className="rounded-2xl border border-slate-200 bg-white p-5"><p className="text-sm text-slate-600">{label}</p><p className="mt-3 text-3xl font-bold tabular-nums">{value}</p></div>)}
    </div>
    <div className="mt-8 grid gap-6 xl:grid-cols-2">
      <section id="tickets" className="scroll-mt-6 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6"><div className="flex flex-wrap items-center justify-between gap-3"><h2 className="text-xl font-bold">My orders</h2><Link href="/" className="text-sm font-semibold text-teal-700 hover:underline">Discover events</Link></div>
        {orders.length === 0 ? <div className="mt-5 rounded-xl border border-dashed border-slate-300 p-8 text-center"><p className="font-semibold">No orders yet</p><p className="mt-2 text-sm text-slate-600">Your event orders will appear here.</p></div> : <div className="mt-5 divide-y divide-slate-100">{orders.map(o => <article key={o.id} className="py-4"><div className="flex flex-wrap items-center justify-between gap-2"><span className="break-all font-semibold">Order {o.public_id}</span><span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium uppercase">{o.status}</span></div><p className="mt-2 text-sm text-slate-600">{o.tickets?.length ?? 0} ticket(s) · {Number(o.total_minor).toLocaleString()} {o.currency}</p></article>)}</div>}
      </section>
      <section id="workspaces" className="scroll-mt-6 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6"><h2 className="text-xl font-bold">My workspaces</h2>{memberships.length === 0 ? <p className="mt-5 rounded-xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-600">No organization memberships yet.</p> : <div className="mt-5 space-y-3">{memberships.map(m => <article key={m.id} className="flex items-center gap-4 rounded-xl border border-slate-200 p-4"><span aria-hidden="true" className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-teal-50 font-bold text-teal-800">{m.organization?.name?.charAt(0) || '?'}</span><div className="min-w-0"><p className="break-words font-semibold">{m.organization?.name ?? 'Organization'}</p><p className="text-sm text-slate-600">{m.organization?.type} · {m.status}</p></div></article>)}</div>}</section>
    </div>
  </PortalLayout>;
}
