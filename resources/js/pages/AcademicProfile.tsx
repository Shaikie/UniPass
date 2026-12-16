import { Head } from '@inertiajs/react';
import PortalLayout from '../components/PortalLayout';
import { field, panel, TaskForm } from '../components/TaskForm';
import { write } from '../http';
import { useText } from '../i18n';

export default function AcademicProfile({user, profile, memberships}: {
  user:{name:string}; profile:{programme:string|null; study_year:number|null}; memberships:{name:string}[];
}) {
  const {t} = useText();
  return <PortalLayout name={user.name}>
    <Head title={t('Academic profile')}/>
    <h1 className="mb-4 text-2xl font-bold">{t('Academic profile')}</h1>
    <section className={panel}>
      <p className="mb-4 text-sm">{t('These optional details are private. They do not verify your student status or change your memberships.')}</p>
      <TaskForm reset={false} label="Save academic profile" onSubmit={async data => {
        const programme = String(data.get('programme') ?? '').trim();
        const year = String(data.get('study_year') ?? '').trim();
        await write('/settings/profile', {programme:programme || null,study_year:year ? Number(year) : null},'PATCH');
        return 'Academic profile saved.';
      }}>
        <label className="block text-sm font-medium">{t('Programme')}<input className={field} name="programme" maxLength={120} defaultValue={profile.programme ?? ''}/></label>
        <label className="block text-sm font-medium">{t('Year of study')}<input className={field} name="study_year" type="number" step={1} min={1} max={12} defaultValue={profile.study_year ?? ''}/></label>
      </TaskForm>
    </section>
    <section className={`mt-4 ${panel}`}>
      <h2 className="font-semibold">{t('Active memberships')}</h2>
      {memberships.length > 0 ? <ul className="mt-2 list-inside list-disc text-sm">{memberships.map((item,index) => <li key={index}>{item.name}</li>)}</ul>
        : <p className="mt-2 text-sm">{t('No active organization membership.')}</p>}
    </section>
  </PortalLayout>;
}
