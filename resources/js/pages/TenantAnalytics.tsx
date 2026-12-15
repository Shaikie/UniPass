import { Head, Link } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { panel } from '../components/TaskForm';

type Event = {id:number;title:string;status:string;capacity?:number;issued:number;cancelled:number;attended:number};
export default function TenantAnalytics({user,organization,events}:{user:{name:string}; organization:{id:number;name:string}; events:Event[]}) {
  return <PortalLayout name={user.name}><Head title="Event analytics"/>
    <h1 className="mb-4 text-3xl font-bold">{organization.name} event analytics</h1>
    <p className="mb-4">Lifetime totals for up to 50 recent events. No attendee details are included.</p>
    <Link className="font-semibold underline" href={`/workspaces/${organization.id}/reports`}>Open date-filtered reports</Link>
    {!events.length && <p className="mt-4">No events yet.</p>}
    <div className="mt-4 grid gap-3 md:grid-cols-2">{events.map(event => {
      const active = Number(event.issued)-Number(event.cancelled);
      return <article className={panel} key={event.id}><h2 className="font-bold">{event.title}</h2><p>{event.status.replaceAll('_',' ')}</p>
        <p>{event.issued} issued · {event.cancelled} cancelled · {event.attended} attended</p>
        {event.capacity ? <p>{active} non-cancelled tickets of {event.capacity} capacity</p> : <p>No declared capacity</p>}
      </article>;
    })}</div>
  </PortalLayout>;
}
