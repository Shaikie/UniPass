import { Head } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { panel } from '../components/TaskForm';
const money = (amount:string, currency:string) => `${currency} ${BigInt(amount).toLocaleString('en-TZ')}`;

type Posted = { currency:string; earned:string; reversed:string; net:string };
type Pending = { currency:string; quoted:string };
export default function PlatformRevenue({user, posted, pending}:{user:{name:string}; posted:Posted[]; pending:Pending[]}) {
  return <PortalLayout name={user.name}><Head title="Platform commission"/>
    <h1 className="mb-4 text-3xl font-bold">Platform commission</h1>
    <p className="mb-4">Amounts are separated by currency. Sandbox ledger activity does not represent real funds.</p>
    <section className={panel}><h2 className="mb-2 text-xl font-bold">Commission posted to the ledger</h2>
      {!posted.length && <p>No commission has been posted.</p>}
      {posted.map(row => <article key={row.currency} className="mb-3"><h3 className="font-semibold">{row.currency}</h3>
        <p>Earned: {money(row.earned,row.currency)}</p><p>Reversed: {money(row.reversed,row.currency)}</p>
        <p>Net booked: {money(row.net,row.currency)}</p></article>)}
    </section>
    <section className={`mt-4 ${panel}`}><h2 className="mb-2 text-xl font-bold">Pending quotes (not earned)</h2>
      {!pending.length && <p>No unexpired pending commission quotes.</p>}
      {pending.map(row => <p key={row.currency}>{money(row.quoted,row.currency)}</p>)}
    </section>
    <section className={`mt-4 ${panel}`}><h2 className="mb-2 text-xl font-bold">Settled commission</h2>
      <p>Not verified. Organizer payouts do not establish that platform commission settled.</p>
    </section>
  </PortalLayout>;
}
