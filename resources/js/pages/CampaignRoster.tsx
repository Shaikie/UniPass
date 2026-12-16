import { Head, Link } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { panel } from '../components/TaskForm';
import { money } from '../http';
import { useText } from '../i18n';

type Row = {reference:string;net_minor:number;status:string};
type Props = {user:{name:string};organization:{id:number;name:string};campaign:{id:number;title:string;currency:string};target:number;payment:string;participants:{data:Row[];prev_page_url:string|null;next_page_url:string|null}};

export default function CampaignRoster({user,organization,campaign,target,payment,participants}:Props) {
  const {t,status} = useText();
  const url = `/workspaces/${organization.id}/campaigns/${campaign.id}/participants`;
  return <PortalLayout name={user.name}><Head title={t("Fixed campaign participation")}/>
    <Link href={`/workspaces/${organization.id}`} className="underline">{organization.name}</Link>
    <h1 className="my-3 text-2xl font-bold">{campaign.title}</h1>
    <section className={panel}>
      <h2 className="font-semibold">{t("Fixed campaign participation")}</h2>
      <p className="my-2 text-sm">{t("Only consenting participants appear here. Anonymous payments are excluded. Outstanding means unpaid, not owed.")}</p>
      <p className="text-sm">{t("Fixed contribution:")} {money(target,campaign.currency)}</p>
      <nav aria-label={t("Payment status filter")} className="my-3 flex flex-wrap gap-3">{['all','paid','partial','outstanding'].map(value => <Link key={value} aria-current={value === payment ? 'page' : undefined} className={value === payment ? 'font-bold underline' : 'underline'} href={`${url}?payment=${value}`}>{value === 'all' ? t("All participants") : status(value)}</Link>)}</nav>
      {!participants.data.length && <p>{t("No participants for this filter.")}</p>}
      <ul className="divide-y">{participants.data.map(row => <li key={row.reference} className="flex flex-wrap items-baseline gap-3 py-3 text-sm"><code className="break-all">{row.reference}</code><span>{status(row.status)}</span><strong>{money(row.net_minor,campaign.currency)}</strong></li>)}</ul>
      <p className="mt-4 flex gap-5">{participants.prev_page_url && <Link href={participants.prev_page_url}>{t("Previous")}</Link>}{participants.next_page_url && <Link href={participants.next_page_url}>{t("Next")}</Link>}</p>
    </section>
  </PortalLayout>;
}
