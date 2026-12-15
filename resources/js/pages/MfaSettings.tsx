import {useText} from '../i18n';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import QRCode from 'qrcode';
import PortalLayout from '../components/PortalLayout';
import { Input, TaskForm, button, panel } from '../components/TaskForm';
import { dateInDar, write } from '../http';

export default function MfaSettings({ user, verified, enabled, forceSignIn, googleAvailable, googleLinked, googleError, loginActivity = [], canRevokeOtherSessions }: {user:{name:string};verified:boolean;enabled:boolean;forceSignIn:boolean;googleAvailable:boolean;googleLinked:boolean;googleError?:string;loginActivity?:{action:string;at:string}[];canRevokeOtherSessions?:boolean}) {
  const {t} = useText();
  const [setup, setSetup] = useState<{secret:string; qr:string}>();
  const [recovery, setRecovery] = useState<string[]>([]);
  return <PortalLayout name={user.name}>
    <Head title={t('Account security')}/>
    <h1 className="mb-5 text-3xl font-bold">{t('Account security')}</h1>
    <section className={panel}><h2 className="mb-3 text-xl font-bold">{t('Two-step verification')}</h2>
      {recovery.length ? <>
        <p role="status" className="mb-2 font-semibold text-teal-900">{t('Two-step verification is enabled.')}</p>
        <p>{t('Save these single-use recovery codes somewhere private. They will not be shown again.')}</p>
        <ul className="my-3 grid grid-cols-1 gap-2 text-sm sm:grid-cols-2">{recovery.map(code => <li key={code}><code className="select-all break-all rounded bg-slate-100 px-2 py-1">{code}</code></li>)}</ul>
      </> : enabled ? <p>{forceSignIn ? t('Sign out and back in with your authenticator before using staff tools.') : t('Two-step verification is enabled.')}</p> : !verified ? <Link className="underline" href="/verify-email">{t('Verify your email before setting up two-step verification.')}</Link> : <>
        <p className="mb-4 text-sm text-slate-600">{t('Staff roles require two-step verification. You can use any authenticator app that supports time-based codes.')}</p>
        {!setup ? <TaskForm label={t('Set up authenticator')} onSubmit={async form => {
          const response = await write<{secret:string;uri:string}>('/settings/security/setup',{password:String(form.get('password'))});
          setSetup({secret:response.secret,qr:await QRCode.toDataURL(response.uri,{width:220,margin:3})});
          return t('Scan the setup code.');
        }}><Input label={t('Current password')} name="password" type="password"/></TaskForm> : <>
          <img alt={t('Authenticator setup QR code')} className="my-3" src={setup.qr} width="220" height="220"/>
          <p className="mb-3 text-sm">{t('Or enter this setup key in your authenticator:')} <code className="select-all break-all">{setup.secret}</code></p>
          <p className="mb-3 text-sm text-slate-600">{t('Do not share the key. This setup expires after five minutes.')}</p>
          <TaskForm label={t('Enable two-step verification')} onSubmit={async form => {
            const result = await write<{recoveryCodes:string[]}>('/settings/security/enable',{code:String(form.get('code')).trim()});
            setRecovery(result.recoveryCodes); setSetup(undefined);
            return t('Two-step verification enabled.');
          }}><Input label={t('Six-digit code')} name="code"/></TaskForm>
          <button type="button" className="mt-3 text-sm underline" onClick={() => setSetup(undefined)}>{t('Start again')}</button>
        </>}
      </>}
    </section>
    {googleAvailable && <section className={'mt-5 '+panel}>
      <h2 className="mb-3 text-xl font-bold">{t('Google sign-in')}</h2>
      {googleError && <p role="alert" className="mb-3 text-sm text-red-700">{t(googleError)}</p>}
      {googleLinked ? <p>{t('Google is linked to this account. Two-step verification still applies.')}</p> : verified ?
        <form action="/settings/security/link-google" method="post" className="space-y-3">
          <p className="text-sm">{t('Link the Google account that uses your verified UniPass email.')}</p>
          <input type="hidden" name="_token" value={document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? ''}/>
          <Input label={t('Current password for linking Google')} name="password" type="password"/>
          <button type="submit" className={button}>{t('Link Google account')}</button>
        </form> : <p>{t('Verify your email before linking Google.')}</p>}
    </section>}
    <section className={`mt-5 ${panel}`}><h2 className="mb-3 text-xl font-bold">Recent account activity</h2>
      <p className="mb-3 text-sm text-slate-600">Your last 20 sign-ins and sign-outs from the past 30 days.</p>
      {loginActivity.length ? <ul className="divide-y divide-slate-200">{loginActivity.map((item,index) => <li className="py-2 text-sm" key={`${item.at}-${index}`}>
        {item.action === 'account.logout' ? 'Signed out' : item.action === 'account.login.mfa' ? 'Signed in with two-step verification' : item.action === 'account.login.google' ? 'Signed in with Google' : 'Signed in with password'} · {dateInDar(item.at)}
      </li>)}</ul> : <p>No recent sign-ins or sign-outs recorded.</p>}
      {canRevokeOtherSessions && <details className="mt-4"><summary className="cursor-pointer font-semibold">Sign out other devices</summary>
        <p className="my-2 text-sm">This keeps your current session and signs out your other active or remembered sessions.</p>
        <TaskForm label="Sign out other devices" onSubmit={async data => {
          await write('/settings/security/revoke-other-sessions',{password:String(data.get('password') ?? '')});
          return 'Other devices signed out.';
        }}><Input name="password" label="Current password" type="password" /></TaskForm>
      </details>}
    </section>
  </PortalLayout>;
}
