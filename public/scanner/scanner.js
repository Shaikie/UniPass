'use strict';
const get = id => document.getElementById(id);
const keyName = 'unipass-scanner-encrypted-v1';
const seconds = () => Math.floor(Date.now()/1000);
const encode = bytes => btoa(Array.from(new Uint8Array(bytes), b=>String.fromCharCode(b)).join(''));
const decode = text => Uint8Array.from(atob(text), ch=>ch.charCodeAt(0));
const languageKey = 'unipass.language';
let language='en', statusMessage, statusDetails, installedMessage='loading';
try { if (localStorage.getItem(languageKey)==='sw') language='sw'; } catch { /* optional storage */ }
const text = (key,params={}) => scannerText[key][language==='sw'?1:0].replace(/\{([a-z]+)\}/g,(match,name)=>Object.hasOwn(params,name)?String(params[name]):match);
const tell = (key,params={}) => { statusDetails=undefined; statusMessage=[key,params]; get('status').textContent=text(key,params); };
function installation(key) { installedMessage=key;get('installation').textContent=text(key); }
function renderLanguage() {
  document.documentElement.lang=language;
  document.title=text('title');
  get('language').value=language;
  for (const element of document.querySelectorAll('[data-text]')) element.textContent=text(element.dataset.text);
  if (statusMessage) tell(...statusMessage);
  else if (statusDetails) renderReceipt();
  installation(installedMessage);
  display();
}
function renderReceipt() {
  const {conflicts,...counts}=statusDetails;
  const reasons=conflicts.map(reason=>Object.hasOwn(scannerText,'status_'+reason)?text('status_'+reason):text('status_other')).join(', ');
  get('status').textContent=text('accepted',counts)+' '+(reasons?text('review',{conflicts:reasons}):text('no_conflicts'));
}
class ScannerError extends Error {
  constructor(key) { super(key); this.key=key; }
}
let state, key, salt, lastCiphertext, busy=false;
function stored() {
  const raw=localStorage.getItem(keyName);
  if (!raw) return null;
  const record=JSON.parse(raw);
  if (!Number.isSafeInteger(record.expires)||record.expires<=seconds()) {localStorage.removeItem(keyName);return null;}
  return record;
}
async function derive(secret, bytes) {
  if (secret.length<16) throw new ScannerError('pass_short');
  const material=await crypto.subtle.importKey('raw',new TextEncoder().encode(secret),'PBKDF2',false,['deriveKey']);
  return crypto.subtle.deriveKey({name:'PBKDF2',salt:bytes,iterations:600000,hash:'SHA-256'},material,{name:'AES-GCM',length:256},false,['encrypt','decrypt']);
}
async function save(next) {
  const iv=crypto.getRandomValues(new Uint8Array(12));
  const expires=next.manifest.reconcile_until;
  const encrypted=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:new TextEncoder().encode(String(expires))}, key,new TextEncoder().encode(JSON.stringify(next)));
  if (stored()?.ciphertext!==lastCiphertext) throw new ScannerError('changed');
  const ciphertext=encode(encrypted);
  localStorage.setItem(keyName,JSON.stringify({expires,salt:encode(salt),iv:encode(iv),ciphertext}));
  lastCiphertext=ciphertext;
  state=next;
}
function display() {
  get('work').hidden=!state;
  get('setup').hidden=Boolean(state);
  if (state) get('active-event').textContent=text('active',{event:state.event,count:state.queue.length});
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
  }).catch(()=>{throw new ScannerError('network');});
  if (!response.ok) {
    if ([401,403,419].includes(response.status)) throw new ScannerError('session');
    if (response.status===409) throw new ScannerError('closed');
    if (response.status===422) throw new ScannerError('invalid_request');
    throw new ScannerError('request_failed');
  }
  const result=await response.json().catch(()=>({}));
  return result;
}
function action(id,handler) {
  get(id).addEventListener('click',async()=>{
    if (busy) return;
    busy=true;
    try { await handler(); display(); }
    catch(error) {tell(error instanceof ScannerError?error.key:'unknown');}
    finally {busy=false;}
  });
}
action('prepare',async()=>{
  if (stored()) throw new ScannerError('restore_first');
  const event=Number(get('event').value);
  if (!Number.isSafeInteger(event)||event<1) throw new ScannerError('event_required');
  salt=crypto.getRandomValues(new Uint8Array(16));
  key=await derive(get('passphrase').value,salt);
  const manifest=await api(event);
  await save({event,manifest,queue:[],seen:[]});
  get('passphrase').value='';
  tell('prepared');
});
action('unlock',async()=>{
  const record=stored();
  if (!record) throw new ScannerError('no_queue');
  try {
    salt=decode(record.salt);
    key=await derive(get('passphrase').value,salt);
    const clear=await crypto.subtle.decrypt({name:'AES-GCM',iv:decode(record.iv),additionalData:new TextEncoder().encode(String(record.expires))},key,decode(record.ciphertext));
    state=JSON.parse(new TextDecoder().decode(clear));
    lastCiphertext=record.ciphertext;
    get('passphrase').value='';
    tell('restored');
  } catch { key=salt=undefined; throw new ScannerError('wrong_pass'); }
});
action('scan',async()=>{
  if (!state||seconds()>state.manifest.expires) throw new ScannerError('scan_expired');
  if (state.queue.length>=100) throw new ScannerError('queue_full');
  const token=get('code').value.trim();
  const parts=/^v1\.([A-Za-z0-9-]+)\.[0-9a-f]{64}$/.exec(token);
  if (!parts) throw new ScannerError('enter_ticket');
  const bytes=await crypto.subtle.digest('SHA-256',new TextEncoder().encode(token));
  const fingerprint=Array.from(new Uint8Array(bytes),byte=>byte.toString(16).padStart(2,'0')).join('');
  if (!state.manifest.fingerprints.includes(fingerprint)||state.seen.includes(fingerprint)) throw new ScannerError('not_found');
  await save({...state,seen:[...state.seen,fingerprint],queue:[...state.queue,{id:crypto.randomUUID(),public_id:parts[1],token,gate:get('gate').value.trim()||null,scanned_unix:seconds()}]});
  get('code').value='';
  tell('provisional');
});
action('sync',async()=>{
  if (!state?.queue.length) throw new ScannerError('nothing_to_sync');
  if (state.manifest.reconcile_until<=seconds()) {localStorage.removeItem(keyName);lock();throw new ScannerError('queue_expired');}
  const {receipts}=await api(state.event,{grant:state.manifest.grant,scans:state.queue.slice(0,25)});
  const received=new Set(receipts.map(item=>item.id));
  const conflicts=receipts.filter(item=>item.result!=='valid');
  await save({...state,queue:state.queue.filter(item=>!received.has(item.id))});
  statusMessage=undefined;
  statusDetails={accepted:receipts.length-conflicts.length,total:receipts.length,conflicts:conflicts.map(item=>item.result)};
  renderReceipt();
});
action('lock',async()=>{lock();tell('locked');});
const clear=async()=>{
  if (confirm(text('confirm_delete'))) {
    localStorage.removeItem(keyName);lock();tell('discarded');
  }
};
action('clear',clear);
action('forget',clear);
setInterval(()=>{
  if (!busy && state && state.manifest.reconcile_until<=seconds()) {stored();lock();tell('queue_expired');}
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
      if (result[0]) get('code').value=result[0].rawValue; else tell('no_photo');
    } catch {tell('bad_photo');}
    finally {image?.close();get('photo').value='';}
  });
}
if ('serviceWorker' in navigator && crypto.subtle) {
  navigator.serviceWorker.register('/scanner/sw.js').then(()=>navigator.serviceWorker.ready).then(()=>{
    installation('ready');
  }).catch(()=>{installation('unavailable');});
} else {installation('secure');}
const selected=new URLSearchParams(location.search).get('event');
if (/^\d+$/.test(selected||'')) get('event').value=selected;
try {stored();} catch {tell('bad_storage');}

get('language').addEventListener('change',event=>{
  language=event.target.value==='sw'?'sw':'en';
  try {localStorage.setItem(languageKey,language);} catch { /* optional storage */ }
  renderLanguage();
});
renderLanguage();
