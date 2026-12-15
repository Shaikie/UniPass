import {useText} from '../i18n';
import { Head, Link, router } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { TaskForm, panel } from '../components/TaskForm';
import { dateInDar, write } from '../http';

type Offer = {id:string; incoming:boolean; expires_at:string; title:string};
export default function TicketTransfers({user, offers}: {user:{name:string}; offers:Offer[]}) {
  const {t} = useText();
  return <PortalLayout name={user.name}><Head title={t('Ticket transfers')}/>
    <h1 className="mb-4 text-3xl font-bold">{t('Ticket transfers')}</h1>
    <Link className="underline" href="/wallet">{t('Back to wallet')}</Link>
    {!offers.length && <p className="mt-4">{t('No active transfer offers.')}</p>}
    <div className="mt-4 space-y-3">{offers.map(offer => <article key={offer.id} className={panel}>
      <h2 className="font-semibold">{offer.title}</h2>
      <p>{offer.incoming ? t('Incoming offer') : t('Outgoing offer')} · Expires {dateInDar(offer.expires_at.replace(' ','T')+'Z')}</p>
      {(offer.incoming ? ['accept','decline'] : ['cancel']).map(decision =>
        <TaskForm key={decision} label={decision[0].toUpperCase()+decision.slice(1)+' transfer'} onSubmit={async () => {
          await write(`/api/ticket-transfers/${offer.id}/decision`, {decision});
          router.reload();
          return t('Transfer updated.');
        }}/>)}
    </article>)}</div>
  </PortalLayout>;
}
