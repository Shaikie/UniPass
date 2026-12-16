import { Head, router } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { TaskForm, panel } from '../components/TaskForm';
import { write } from '../http';

export default function NoticePreferences({user, preferences}: {user:{name:string}; preferences:Partial<Record<'in_app'|'email'|'sms'|'push',boolean>>}) {
  return <PortalLayout name={user.name}><Head title="Notification preferences"/>
    <section className={panel}>
      <h1 className="text-2xl font-bold">Notification preferences</h1>
      <p className="my-3 text-sm">These settings are for optional notices. Financial receipts and important security notices cannot be silenced.</p>
      <p className="my-3 text-sm">Optional SMS and push preferences are saved for future use. Those channels are not connected.</p>
      {([['in_app','In-app'],['email','Email'],['sms','SMS'],['push','Push']] as const).map(([channel,label]) => <div key={channel} className="mt-3 rounded border p-3">
        <TaskForm label={`Save ${label} preference`} reset={false} onSubmit={async form => {
          await write('/api/notification-preferences', {channel, enabled:form.has('enabled')}, 'PUT');
          router.reload();
          return 'Optional notice preference saved.';
        }}><label className="text-sm"><input type="checkbox" name="enabled" defaultChecked={preferences[channel] ?? channel === 'in_app'}/> Enable optional {label} notices</label></TaskForm>
      </div>)}
    </section></PortalLayout>;
}
