'use strict';
const get = id => document.getElementById(id);
const keyName = 'unipass-scanner-encrypted-v1';
const seconds = () => Math.floor(Date.now()/1000);
const encode = bytes => btoa(Array.from(new Uint8Array(bytes), b=>String.fromCharCode(b)).join(''));
const decode = text => Uint8Array.from(atob(text), ch=>ch.charCodeAt(0));
const tell = text => { get('status').textContent = text; };
let state, key, salt, lastCiphertext, busy=false;
function stored() {
  const raw=localStorage.getItem(keyName);
  if (!raw) return null;
  const record=JSON.parse(raw);
  if (!Number.isSafeInteger(record.expires)||record.expires<=seconds()) {localStorage.removeItem(keyName);return null;}
  return record;
}
async function derive(secret, bytes) {
  if (secret.length<16) throw new Error('Use an offline passphrase of at least 16 characters.');
  const material=await crypto.subtle.importKey('raw',new TextEncoder().encode(secret),'PBKDF2',false,['deriveKey']);
  return crypto.subtle.deriveKey({name:'PBKDF2',salt:bytes,iterations:600000,hash:'SHA-256'},material,{name:'AES-GCM',length:256},false,['encrypt','decrypt']);
}
async function save(next) {
  const iv=crypto.getRandomValues(new Uint8Array(12));
  const expires=next.manifest.reconcile_until;
  const encrypted=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:new TextEncoder().encode(String(expires))}, key,new TextEncoder().encode(JSON.stringify(next)));
  if (stored()?.ciphertext!==lastCiphertext) throw new Error('The saved queue changed in another tab. Lock and restore the latest version.');
  const ciphertext=encode(encrypted);
  localStorage.setItem(keyName,JSON.stringify({expires,salt:encode(salt),iv:encode(iv),ciphertext}));
  lastCiphertext=ciphertext;
  state=next;
}
function display() {
  get('work').hidden=!state;
  get('setup').hidden=Boolean(state);
  if (state) get('active-event').textContent=`Event ${state.event} · ${state.queue.length} queued`;
}
function lock() {
  key=state=salt=lastCiphertext=undefined;
  get('passphrase').value=get('code').value=get('gate').value='';
  display();
}
async function api(event, body) {
  const cookie=document.cookie.split('; ').find(item=>item.startsWith('XSRF-TOKEN='));
  const response=await fetch(`/api/events/${event}/offline-checkin`, {
    method:body?'POST':'GET', cache:'no-store', credentials:'same-origin',
    headers:{Accept:'application/json',...(body?{'Content-Type':'application/json','X-XSRF-TOKEN':cookie?decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)):''}:{})},
    body:body?JSON.stringify(body):undefined,
  });
  const result=await response.json().catch(()=>({}));
  if (!response.ok) throw new Error(result.message||'Offline scanner request failed.');
  return result;
}
function action(id,handler) {
  get(id).addEventListener('click',async()=>{
    if (busy) return;
    busy=true;
    try { await handler(); display(); }
    catch(error) {tell(error instanceof Error?error.message:'Could not complete the action.');}
    finally {busy=false;}
  });
}
action('prepare',async()=>{
  if (stored()) throw new Error('Restore and sync your existing queue, or discard it before preparing again.');
  const event=Number(get('event').value);
  if (!Number.isSafeInteger(event)||event<1) throw new Error('Enter the event ID from your workspace.');
  salt=crypto.getRandomValues(new Uint8Array(16));
  key=await derive(get('passphrase').value,salt);
  const manifest=await api(event);
  await save({event,manifest,queue:[],seen:[]});
  get('passphrase').value='';
  tell('Prepared. You can now scan offline for up to 30 minutes.');
});
action('unlock',async()=>{
  const record=stored();
  if (!record) throw new Error('No unexpired scanner queue was saved on this device.');
  try {
    salt=decode(record.salt);
    key=await derive(get('passphrase').value,salt);
    const clear=await crypto.subtle.decrypt({name:'AES-GCM',iv:decode(record.iv),additionalData:new TextEncoder().encode(String(record.expires))},key,decode(record.ciphertext));
    state=JSON.parse(new TextDecoder().decode(clear));
    lastCiphertext=record.ciphertext;
    get('passphrase').value='';
    tell('Saved scanner queue restored.');
  } catch { key=salt=undefined; throw new Error('Incorrect passphrase or damaged saved queue.'); }
});
action('scan',async()=>{
  if (!state||seconds()>state.manifest.expires) throw new Error('The offline window expired. Sync what is queued and prepare again.');
  if (state.queue.length>=100) throw new Error('Sync the queue before scanning more tickets.');
  const token=get('code').value.trim();
  const parts=/^v1\.([A-Za-z0-9-]+)\.[0-9a-f]{64}$/.exec(token);
  if (!parts) throw new Error('Enter a complete UniPass ticket code.');
  const bytes=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(token));
  const fingerprint=Array.from(new Uint8Array(bytes),byte=>byte.toString(16).padStart(2,'0')).join('');
  if (!state.manifest.fingerprints.includes(fingerprint)||state.seen.includes(fingerprint)) throw new Error('Ticket not on this list or already scanned on this device.');
  await save({...state,seen:[...state.seen,fingerprint],queue:[...state.queue,{id:crypto.randomUUID(),public_id:parts[1],token,gate:get('gate').value.trim()||null,scanned_unix:seconds()}]});
  get('code').value='';
  tell('Provisional match. Scan queued for server verification.');
});
action('sync',async()=>{
  if (!state?.queue.length) throw new Error('There are no scans to sync.');
  if (state.manifest.reconcile_until<=seconds()) {localStorage.removeItem(keyName);lock();throw new Error('Saved queue expired.');}
  const {receipts}=await api(state.event,{grant:state.manifest.grant,scans:state.queue.slice(0,25)});
  const received=new Set(receipts.map(item=>item.id));
  const conflicts=receipts.filter(item=>item.result!=='valid');
  await save({...state,queue:state.queue.filter(item=>!received.has(item.id))});
  tell(`Server accepted ${receipts.length-conflicts.length} of ${receipts.length}. ${conflicts.length?`Review: ${conflicts.map(item=>item.result).join(', ')}`:'No conflicts in this batch.'}`);
});
action('lock',async()=>{lock();tell('Scanner locked.');});
const clear=async()=>{
  if (confirm('Discard the stored scan list and all queued scans?')) {
    localStorage.removeItem(keyName);lock();tell('Scanner data discarded.');
  }
};
action('clear',clear);
action('forget',clear);
setInterval(()=>{
  if (!busy && state && state.manifest.reconcile_until<=seconds()) {stored();lock();tell('Saved queue expired.');}
},30000);
if ('BarcodeDetector' in window) {
  get('photo-label').hidden=false;
  get('photo').addEventListener('change',async()=>{
    const file=get('photo').files[0];
    if (!file) return;
    let image;
    try {
      image=await createImageBitmap(file);
      const result=await new BarcodeDetector({formats:['qr_code']}).detect(image);
      if (result[0]) get('code').value=result[0].rawValue; else tell('No ticket QR found in that image.');
    } catch {tell('Could not read the photo. Paste the ticket code instead.');}
    finally {image?.close();get('photo').value='';}
  });
}
if ('serviceWorker' in navigator && crypto.subtle) {
  navigator.serviceWorker.register('/scanner/sw.js').then(()=>navigator.serviceWorker.ready).then(()=>{
    get('installation').textContent='Offline app ready. To install, use your browser’s Add to Home Screen option if available.';
  }).catch(()=>{get('installation').textContent='Offline app unavailable. Use the scanner in your UniPass workspace.';});
} else {get('installation').textContent='Offline scanning requires a secure browser.';}
const selected=new URLSearchParams(location.search).get('event');
if (/^\d+$/.test(selected||'')) get('event').value=selected;
try {stored();} catch {tell('Saved scanner data could not be opened.');}
