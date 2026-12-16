import { Head } from '@inertiajs/react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { panel } from '../components/TaskForm';
const money = (amount:string, currency:string, language:string) => `${currency} ${BigInt(amount).toLocaleString(language === 'sw' ? 'sw-TZ' : 'en-TZ')}`;

type Posted = { currency:string; earned:string; reversed:string; net:string };
type Pending = { currency:string; quoted:string };
export default function PlatformRevenue({user, posted, pending}:{user:{name:string}; posted:Posted[]; pending:Pending[]}) {
  const {t,language} = useText();
  return <PortalLayout name={user.name}><Head title={t("Platform commission")}/>
    <h1 className="mb-4 text-3xl font-bold">{t("Platform commission")}</h1>
    <p className="mb-4">{t("Amounts are separated by currency. Sandbox ledger activity does not represent real funds.")}</p>
    <section className={panel}><h2 className="mb-2 text-xl font-bold">{t("Commission posted to the ledger")}</h2>
      {!posted.length && <p>{t("No commission has been posted.")}</p>}
      {posted.map(row => <article key={row.currency} className="mb-3"><h3 className="font-semibold">{row.currency}</h3>
        <p>{t("Earned: {amount}", undefined, {amount:money(row.earned,row.currency,language)})}</p><p>{t("Reversed: {amount}", undefined, {amount:money(row.reversed,row.currency,language)})}</p>
        <p>{t("Net booked: {amount}", undefined, {amount:money(row.net,row.currency,language)})}</p></article>)}
    </section>
    <section className={`mt-4 ${panel}`}><h2 className="mb-2 text-xl font-bold">{t("Pending quotes (not earned)")}</h2>
      {!pending.length && <p>{t("No unexpired pending commission quotes.")}</p>}
      {pending.map(row => <p key={row.currency}>{money(row.quoted,row.currency,language)}</p>)}
    </section>
    <section className={`mt-4 ${panel}`}><h2 className="mb-2 text-xl font-bold">{t("Settled commission")}</h2>
      <p>{t("Not verified. Organizer payouts do not establish that platform commission settled.")}</p>
    </section>
  </PortalLayout>;
}
