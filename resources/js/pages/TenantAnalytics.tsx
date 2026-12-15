import { Head, Link } from '@inertiajs/react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { panel } from '../components/TaskForm';

type Event = {id:number;title:string;status:string;capacity?:number;issued:number;cancelled:number;attended:number};
export default function TenantAnalytics({user,organization,events}:{user:{name:string}; organization:{id:number;name:string}; events:Event[]}) {
  const {t,status} = useText();
  return <PortalLayout name={user.name}><Head title={t("Event analytics")}/>
    <h1 className="mb-4 text-3xl font-bold">{t("{organization} event analytics", undefined, {organization:organization.name})}</h1>
    <p className="mb-4">{t("Lifetime totals for up to 50 recent events. No attendee details are included.")}</p>
    <Link className="font-semibold underline" href={`/workspaces/${organization.id}/reports`}>{t("Open date-filtered reports")}</Link>
    {!events.length && <p className="mt-4">{t("No events yet.")}</p>}
    <div className="mt-4 grid gap-3 md:grid-cols-2">{events.map(event => {
      const active = Number(event.issued)-Number(event.cancelled);
      return <article className={panel} key={event.id}><h2 className="font-bold">{event.title}</h2><p>{status(event.status)}</p>
        <p>{t("{issued} issued · {cancelled} cancelled · {attended} attended", undefined, {issued:event.issued,cancelled:event.cancelled,attended:event.attended})}</p>
        {event.capacity ? <p>{t("{active} non-cancelled tickets of {capacity} capacity", undefined, {active,capacity:event.capacity})}</p> : <p>{t("No declared capacity")}</p>}
      </article>;
    })}</div>
  </PortalLayout>;
}
