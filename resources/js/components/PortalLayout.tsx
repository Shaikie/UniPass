import React, { type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';

export default function PortalLayout({ name, children }: { name: string; children: ReactNode }) {
  const current = usePage().url.split('?')[0];
  const links = [['/dashboard','Overview'], ['/wallet','Ticket wallet'], ['/contribution-schedules','Contribution schedules'], ['/settings/security','Account security'], ['/account/privacy','Privacy and data'], ['/settings/notifications','Notifications'], ['/dashboard#workspaces','Workspaces'], ['/institutions/onboarding','University onboarding'], ['/#events','Explore campus']];
  return <div className="min-h-screen bg-slate-50 text-slate-900 lg:grid lg:grid-cols-[240px_minmax(0,1fr)]">
    <a href="#main-content" className="sr-only focus:not-sr-only focus:absolute focus:z-50 focus:bg-white focus:p-4">Skip to content</a>
    <aside className="bg-slate-950 px-5 py-5 text-white lg:sticky lg:top-0 lg:h-screen lg:p-7">
      <Link href="/" className="inline-flex items-center gap-3 text-xl font-bold"><span aria-hidden="true" className="grid h-9 w-9 place-items-center rounded-xl bg-teal-300 text-slate-950">U</span>UniPass</Link>
      <nav aria-label="Student portal" className="mt-6 flex flex-wrap gap-2 lg:mt-12 lg:flex-col">
        {links.map(([href, label]) => <Link key={href} href={href} aria-current={current === href ? 'page' : undefined} className={`rounded-xl px-4 py-3 text-sm font-semibold hover:bg-white/10 ${current === href ? 'bg-white/10 text-teal-200' : 'text-slate-200'}`}>{label}</Link>)}
        <Link href="/logout" method="post" as="button" className="rounded-xl px-4 py-3 text-left text-sm text-slate-200 hover:bg-white/10">Sign out</Link>
      </nav>
    </aside>
    <div className="min-w-0"><div className="flex items-center justify-between border-b border-slate-200 bg-white px-5 py-4 sm:px-8"><span className="text-sm font-semibold text-slate-600">My portal</span><span className="max-w-[60%] truncate rounded-full bg-teal-50 px-4 py-2 text-sm font-semibold text-teal-900">{name}</span></div><main id="main-content" className="mx-auto max-w-7xl p-5 sm:p-8 lg:p-10">{children}</main></div>
  </div>;
}
