import { Head, Link, router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { button, Input, panel } from '../components/TaskForm';
import { money } from '../http';

type Props = {
  user: { name: string }; organization: { id: number; name: string }; from: string; to: string;
  events: { data: { title: string; issued: number; attended: number }[]; prev_page_url: string|null; next_page_url: string|null; current_page: number };
  metrics: Record<string, number>|null;
};
export default function Reports({ user, organization, from, to, events, metrics }: Props) {
  const {t} = useText();
  const url = `/workspaces/${organization.id}/reports`;
  const download = (format: string) => `${url}?${new URLSearchParams({from,to,format})}`;
  function filter(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    router.get(url, { from:String(form.get('from')), to:String(form.get('to')) });
  }
  return <PortalLayout name={user.name}>
    <Head title={t("Organization reports")}/>
    <Link className="text-sm font-semibold text-teal-800" href={`/workspaces/${organization.id}`}>← {organization.name}</Link>
    <h1 className="my-4 text-3xl font-bold">{t("Organization reports")}</h1>
    <p className="mb-5 text-slate-600">{t("Date ranges include both days in Dar es Salaam time. Payment figures are sandbox activity, not money received or settled.")}</p>
    <section className={panel}>
      <form onSubmit={filter} className="flex flex-wrap items-end gap-4">
        <Input label="From" name="from" type="date" value={from}/>
        <Input label="To" name="to" type="date" value={to}/>
        <button type="submit" className={button}>{t("Apply dates")}</button>
        {['csv', 'pdf', 'xlsx'].map(format => <a key={format} className="pb-2 text-sm font-semibold text-teal-800 underline" href={download(format)}>{t('Download {format}',undefined,{format:format.toUpperCase()})}</a>)}
      </form>
    </section>
    {metrics && <section className={`mt-5 ${panel}`}><h2 className="mb-4 text-xl font-bold">{t("Sandbox finance")}</h2>
      <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">{Object.entries(metrics).map(([label, total]) => <div key={label} className="rounded-xl bg-slate-50 p-4"><dt className="text-sm">{t(label)}</dt><dd className="mt-2 text-xl font-semibold">{money(total)}</dd></div>)}</dl>
      <p className="mt-3 text-sm text-slate-600">{t("Payments are counted on their confirmation date; refunds and approved expenses are counted on their completion or decision date.")}</p>
    </section>}
    <section className={`mt-5 ${panel}`}>
      <h2 className="mb-4 text-xl font-bold">{t("Event activity")}</h2>
      {!events.data.length ? <p>{t("No ticket issues or successful check-ins in this date range.")}</p> : <div className="overflow-x-auto"><table className="w-full border-collapse text-left text-sm"><thead><tr className="border-b"><th scope="col" className="py-2">{t("Event")}</th><th scope="col">{t("Tickets issued")}</th><th scope="col">{t("Valid check-ins")}</th></tr></thead><tbody>{events.data.map((row, index) => <tr key={index} className="border-b"><td className="py-2">{row.title}</td><td>{row.issued}</td><td>{row.attended}</td></tr>)}</tbody></table></div>}
      {(events.prev_page_url || events.next_page_url) && <nav aria-label={t("Event report pages")} className="mt-4 flex gap-4 text-sm">{events.prev_page_url && <Link href={events.prev_page_url}>{t("Previous")}</Link>}<span>{t('Page {number}',undefined,{number:events.current_page})}</span>{events.next_page_url && <Link href={events.next_page_url}>{t("Next")}</Link>}</nav>}
    </section>
  </PortalLayout>;
}
