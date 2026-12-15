import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, field, panel } from '../components/TaskForm';
import { dateInDar, write } from '../http';

type Term = { id: number; name: string; starts_at: string; expires_at: string };
type Assignment = { id: number; user_id: number; name: string; role: string; starts_at: string; expires_at: string|null; revoked_at: string|null };
type Page<T> = { data: T[]; prev_page_url: string|null; next_page_url: string|null; current_page: number };
type Invitation = { id:number; email:string; expires_at:string };
type Props = { user: { id: number; name: string }; organization: { id: number; name: string }; terms: Page<Term>; upcomingTerms: Pick<Term, 'id'|'name'>[]; roles: string[]; assignments: Page<Assignment>; invitations: Invitation[] };

const read = (form: FormData, field: string) => String(form.get(field) ?? '').trim();
const asDarTime = (form: FormData, field: string) => `${read(form, field)}:00+03:00`;
const date = (value: string) => dateInDar(value.replace(' ', 'T') + 'Z');

function Pagination({page, label}: {page: Page<unknown>; label: string}) {
  if (!page.prev_page_url && !page.next_page_url) return null;
  return <nav aria-label={label} className="mt-4 flex flex-wrap gap-4 text-sm">{
    page.prev_page_url && <Link preserveScroll href={page.prev_page_url}>Previous</Link>
  }<span>Page {page.current_page}</span>{
    page.next_page_url && <Link preserveScroll href={page.next_page_url}>Next</Link>
  }</nav>;
}

export default function Staff({ user, organization, terms, upcomingTerms, roles, assignments, invitations = [] }: Props) {
  const [invitationUrl, setInvitationUrl] = useState('');
  const url = `/workspaces/${organization.id}/staff`;
  async function save(path: string, body: Record<string, unknown>, message: string, method = 'POST') {
    await write(url + path, body, method);
    router.reload();
    return message;
  }

  return <PortalLayout name={user.name}>
    <Head title="Staff access"/>
    <Link className="text-sm font-semibold text-teal-800" href={`/workspaces/${organization.id}`}>← {organization.name}</Link>
    <h1 className="my-4 text-3xl font-bold">Staff access and leadership terms</h1>
    <p className="mb-6 text-slate-600">Give verified members access for a set term. Access ends automatically, while their ordinary membership remains.</p>
    <section className={`${panel} mb-6`}>
      <h2 className="mb-3 text-xl font-bold">Invite a member</h2>
      <p className="mb-3 text-sm">Share the seven-day link privately. Only the verified email you enter can use it. An invitation does not grant a staff role.</p>
      <TaskForm label="Create invitation" onSubmit={async form => {
        const result = await write<{url:string}>(url + '/invitations', {email:read(form, 'email')});
        setInvitationUrl(result.url);
        router.reload({only:['invitations']});
        return 'Invitation created. Share the link below.';
      }}><Input label="Invitee email address" name="email" type="email"/></TaskForm>
      {invitationUrl && <label className="mt-3 block text-sm font-semibold">Copy invitation link
        <input className={field} value={invitationUrl} readOnly onFocus={event => event.currentTarget.select()}/>
      </label>}
      <ul>{invitations.map(invite => <li key={invite.id} className="mt-3 border-t py-2">
        <p>{invite.email} · expires {date(invite.expires_at)}</p>
        <TaskForm label="Revoke invitation" onSubmit={() => {
          setInvitationUrl('');
          return save(`/invitations/${invite.id}`, {}, 'Invitation revoked.', 'DELETE');
        }}/>
      </li>)}</ul>
    </section>
    <section className={`${panel} mb-6`}>
      <h2 className="mb-3 text-xl font-bold">Manage membership</h2>
      <p className="mb-3 text-sm">Suspension applies only in this organization and revokes staff access. Reactivation restores membership, not staff roles.</p>
      <TaskForm label="Update membership" onSubmit={form => save('/memberships', {email:read(form,'email'), status:read(form,'status')}, 'Membership updated.', 'PATCH')}>
        <Input label="Member email address" name="email" type="email"/>
        <label className="block text-sm font-medium">New status<select name="status" className={field}><option value="suspended">Suspend</option><option value="active">Reactivate</option></select></label>
      </TaskForm>
    </section>
    <div className="grid gap-6 lg:grid-cols-2">
      <section className={panel}>
        <h2 className="mb-3 text-xl font-bold">Create a leadership term</h2>
        <p className="mb-4 text-sm text-slate-600">Enter the dates in Dar es Salaam time.</p>
        <TaskForm label="Create term" onSubmit={form => save('/terms', {name:read(form, 'name'), starts_at:asDarTime(form, 'start'), expires_at:asDarTime(form, 'end')}, 'Term created.')}>
          <Input label="Term name" name="name"/>
          <Input label="Starts at" type="datetime-local" name="start"/>
          <Input label="Ends at" type="datetime-local" name="end"/>
        </TaskForm>
      </section>
      <section className={panel}>
        <h2 className="mb-3 text-xl font-bold">Assign a staff role</h2>
        {!upcomingTerms.length ? <p>Create a current or upcoming term before assigning a role.</p> :
          <TaskForm label="Assign role" onSubmit={form => save('/assignments', {email:read(form, 'email'), role:read(form, 'role'), term_id:Number(read(form, 'term'))}, 'Role assignment saved.')}>
            <Input label="Member’s verified email address" name="email" type="email"/>
            <label className="block text-sm font-medium">Role<select className={field} name="role">{roles.map(role => <option key={role}>{role}</option>)}</select></label>
            <label className="block text-sm font-medium">Leadership term<select className={field} name="term">{upcomingTerms.map(term => <option value={term.id} key={term.id}>{term.name}</option>)}</select></label>
          </TaskForm>}
      </section>
      <section className={panel}>
        <h2 className="mb-3 text-xl font-bold">Leadership term history</h2>
        {!terms.data.length && <p>No terms have been created.</p>}
        <ul className="divide-y divide-slate-200">
          {terms.data.map(term => <li className="py-3" key={term.id}><strong>{term.name}</strong><p className="text-sm">{date(term.starts_at)} to {date(term.expires_at)}</p></li>)}
        </ul>
        <Pagination page={terms} label="Leadership term pages"/>
      </section>
      <section className={panel}>
        <h2 className="mb-3 text-xl font-bold">Staff assignments</h2>
        {!assignments.data.length && <p>No staff assignments yet.</p>}
        <ul className="divide-y divide-slate-200">
          {assignments.data.map(assignment => <li className="py-3" key={assignment.id}>
            <p><strong>{assignment.name}</strong> · {assignment.role}</p>
            <p className="my-1 text-sm">{assignment.revoked_at ? `Revoked ${date(assignment.revoked_at)}` : `Starts ${date(assignment.starts_at)}${assignment.expires_at ? ` · Ends ${date(assignment.expires_at)}` : ' · No expiry'}`}</p>
            {!assignment.revoked_at && assignment.role !== 'organization-admin' && Number(assignment.user_id) !== user.id &&
              <details className="text-sm"><summary className="cursor-pointer text-red-700">Remove access</summary><div className="mt-2"><TaskForm label="Confirm access removal" onSubmit={() => save(`/assignments/${assignment.id}`,{},'Role revoked.', 'DELETE')}/></div></details>}
          </li>)}
        </ul>
        <Pagination page={assignments} label="Staff assignment pages"/>
      </section>
    </div>
  </PortalLayout>;
}
