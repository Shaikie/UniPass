import { Head, Link, router } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { TaskForm, panel } from '../components/TaskForm';
import { money, write } from '../http';
import { useText } from '../i18n';

type Props = {user:{name:string};campaign:{id:number;title:string;currency:string};target:number;eligible:boolean;participant:{reference:string;net_minor:number;status:string}|null};

export default function CampaignParticipation({user,campaign,target,eligible,participant}:Props) {
  const {t,status} = useText();
  const url = `/campaigns/${campaign.id}/participation`;
  return <PortalLayout name={user.name}><Head title={t("My campaign progress")}/>
    <Link href="/#campaigns" className="underline">{t("Campus causes")}</Link>
    <h1 className="my-3 text-2xl font-bold">{campaign.title}</h1>
    <div className={panel}>
      <h2 className="font-semibold">{t("My campaign progress")}</h2>
      <p className="my-2 text-sm">{t("Participation is optional. It does not create a debt or start a payment.")}</p>
      {participant ? <>
        <p>{t("Tracking reference")}: <code className="break-all">{participant.reference}</code></p>
        <p className="my-2">{status(participant.status)} · {money(participant.net_minor,campaign.currency)} / {money(target,campaign.currency)}</p>
        <TaskForm label="Stop sharing progress" onSubmit={async () => { await write(url,{},'DELETE'); if (eligible) router.reload(); else router.visit('/#campaigns'); return 'Progress sharing stopped.'; }}/>
      </> : eligible ? <TaskForm label="Share campaign progress" onSubmit={async () => { await write(url,{consent:true}); router.reload(); return 'Progress sharing enabled.'; }}>
        <label className="flex gap-2 text-sm"><input type="checkbox" required/> {t("I agree to share non-anonymous payments, including earlier ones, under a random reference. The roster does not show my name.")}</label>
      </TaskForm> : <p>{t("An active membership and verified email are required while this campaign is open.")}</p>}
    </div>
  </PortalLayout>;
}
