import { Head, router } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { TaskForm, panel } from '../components/TaskForm';
import { write } from '../http';

export default function AcceptInvitation({user, organization, acceptUrl}: {user:{name:string}; organization:{name:string}; acceptUrl:string}) {
  return <PortalLayout name={user.name}><Head title="Membership invitation"/>
    <section className={panel}>
      <h1 className="text-2xl font-bold">Join {organization.name}</h1>
      <p className="my-3 text-sm">Accept to become a member. This does not grant staff access.</p>
      <TaskForm label="Accept invitation" onSubmit={async () => {
        const result = await write<{workspace:string}>(acceptUrl);
        router.visit(result.workspace);
        return 'Membership confirmed.';
      }}/>
    </section>
  </PortalLayout>;
}
