import { Head, Link, router } from '@inertiajs/react';
import { useText } from '../i18n';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, field, panel } from '../components/TaskForm';
import { write } from '../http';

type Item = { id:number; name:string };
type RecordRow = { id:number; from_user_id:number; to_user_id:number; status:string; transition_summary:string; position:string };
type Props = { user:Item; organization:Item; admin:boolean; manage:boolean; positions:Item[]; terms:Item[]; members:Item[]; handovers:RecordRow[] };
const fieldText = (data:FormData, key:string) => String(data.get(key) || '').trim();
const fieldId = (data:FormData, key:string) => Number(data.get(key));

function Pick({name,label,items}: {name:string;label:string;items:Item[]}) {
  const {t} = useText();
  return <label className="block text-sm font-medium">{t(label)}<select required className={field} name={name}>
    {items.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
  </select></label>;
}

export default function Leadership({user,organization,admin,manage,positions,terms,members,handovers}:Props) {
  const {t, status} = useText();
  const base = `/api/workspaces/${organization.id}/leadership`;
  const other = members.filter(member => Number(member.id) !== Number(user.id));
  async function submit(path:string, data:Record<string,unknown>, message:string) {
    await write(base+path, data); router.reload(); return message;
  }
  return <PortalLayout name={user.name}>
    <Head title={t("Formal leadership handovers")} />
    <h1 className="mb-2 text-3xl font-bold">{t("Formal leadership handovers")}</h1>
    <p className="mb-3">{t("A successor must acknowledge the handover and a separate administrator must approve it. System permissions do not transfer.")}</p>
    <Link href={`/workspaces/${organization.id}`} className="mb-4 inline-block text-teal-800 underline">{t('Back to {name}', undefined, {name:organization.name})}</Link>
    <div className="space-y-4">
      {admin && <section className={panel}><h2 className="mb-2 font-bold">{t("Record a position for the current term")}</h2>
        {terms.length && members.length ? <TaskForm label="Create position" onSubmit={data => submit('/positions',{
          term_id:fieldId(data,'term_id'),holder_id:fieldId(data,'holder_id'),name:fieldText(data,'name'),
        },'Position created; access unchanged.')}>
          <Input name="name" label="Position name" /><Pick name="term_id" label="Term" items={terms} /><Pick name="holder_id" label="Current holder" items={members} />
        </TaskForm> : <p>{t("Create an active leadership term and verify the intended holder’s membership first.")}</p>}
      </section>}
      {manage && <section className={panel}><h2 className="mb-2 font-bold">{t("Start a formal handover")}</h2>
        {positions.length && other.length ? <TaskForm label="Send to successor" onSubmit={data => submit('/handovers',{
          position_id:fieldId(data,'position_id'),successor_id:fieldId(data,'successor_id'),transition_summary:fieldText(data,'transition_summary'),checklist_complete:data.has('checklist_complete'),
        },'Handover sent to the successor.')}>
          <Pick name="position_id" label="Position you hold" items={positions} /><Pick name="successor_id" label="Verified successor" items={other} />
          <label className="block text-sm">{t("Outstanding responsibilities and next steps")}<textarea className={field} name="transition_summary" required minLength={10} maxLength={2000}/></label>
          <label className="flex items-center gap-2 text-sm"><input name="checklist_complete" type="checkbox" required /> { t("I checked the records, assets, and access list. I did not include secrets.")}</label>
        </TaskForm> : <p>{t("You need a current position and another verified member.")}</p>}
      </section>}
      <section className={panel}><h2 className="mb-2 font-bold">{t("Handover records")}</h2>{!handovers.length && <p>{t("No records to show.")}</p>}
        {handovers.map(row => {
          const incoming = Number(row.to_user_id) === Number(user.id);
          const outgoing = Number(row.from_user_id) === Number(user.id);
          const path = `/handovers/${row.id}`;
          return <details key={row.id} className="mb-2 rounded border p-3"><summary>{row.position} · {status(row.status)}</summary>
            <p className="my-2 whitespace-pre-wrap text-sm">{row.transition_summary}</p>
            {incoming && row.status === 'pending' && <TaskForm label="Respond to handover" onSubmit={data => submit(path,{action:fieldText(data,'action'),...(data.has('acknowledged') ? {acknowledged:true} : {})},'Response recorded.')}>
              <label className="block text-sm">{t("Decision")}<select name="action" className={field}><option value="decline">{t("Decline")}</option><option value="accept">{t("Accept")}</option></select></label>
              <label className="text-sm"><input name="acknowledged" type="checkbox" /> { t("I reviewed the transition records (required to accept).")}</label>
            </TaskForm>}
            {outgoing && ['pending','accepted'].includes(row.status) && <TaskForm label="Withdraw handover" onSubmit={() => submit(path,{action:'withdraw'},'Handover withdrawn.')} />}
            {admin && !incoming && !outgoing && row.status === 'accepted' && <TaskForm label="Record independent decision" onSubmit={data => submit(path,{action:fieldText(data,'action')},'Decision recorded. System access is unchanged.')}>
              <label className="block text-sm">{t("Decision")}<select name="action" className={field}><option value="reject">{t("Reject")}</option><option value="approve">{t("Approve")}</option></select></label>
            </TaskForm>}
          </details>;
        })}
      </section>
    </div>
  </PortalLayout>;
}
