'use strict';
const scannerText = Object.freeze({
  "title": [
    "UniPass Gate Scanner",
    "Kichanganuzi cha Tiketi cha UniPass"
  ],
  "intro": [
    "Prepare online before losing connectivity. Offline matches are provisional until the server confirms them. Keep the same signed-in browser session for sync.",
    "Andaa ukiwa na intaneti. Matokeo ya skani bila intaneti ni ya muda hadi seva iyathibitishe. Tumia kipindi kilekile cha kuingia kwenye kivinjari ili kutuma skani."
  ],
  "language": [
    "Language",
    "Lugha"
  ],
  "loading": [
    "Preparing the offline app…",
    "Inaandaa programu ya kutumia bila intaneti…"
  ],
  "setup": [
    "Prepare or restore",
    "Andaa au rejesha"
  ],
  "event_id": [
    "Event ID from your workspace",
    "Namba ya tukio kutoka eneo lako la kazi"
  ],
  "passphrase": [
    "Offline passphrase (at least 16 characters; do not use your account password)",
    "Kauli ya siri ya skani (angalau herufi 16; usitumie nenosiri la akaunti yako)"
  ],
  "prepare": [
    "Prepare online",
    "Andaa ukiwa na intaneti"
  ],
  "unlock": [
    "Restore saved queue",
    "Rejesha skani zilizohifadhiwa"
  ],
  "forget": [
    "Discard saved queue",
    "Futa skani zilizohifadhiwa"
  ],
  "gate": [
    "Gate (optional)",
    "Lango (si lazima)"
  ],
  "code": [
    "Ticket code",
    "Msimbo wa tiketi"
  ],
  "photo": [
    "Read a QR photo",
    "Soma msimbo wa QR kutoka kwenye picha"
  ],
  "scan": [
    "Check offline",
    "Kagua tiketi bila intaneti"
  ],
  "sync": [
    "Sync queued scans",
    "Tuma skani zilizohifadhiwa"
  ],
  "lock": [
    "Lock",
    "Funga kichanganuzi"
  ],
  "clear": [
    "Discard saved list and queue",
    "Futa orodha na skani zilizohifadhiwa"
  ],
  "return": [
    "Return to UniPass",
    "Rudi UniPass"
  ],
  "pass_short": [
    "Use an offline passphrase of at least 16 characters.",
    "Tumia kauli ya siri yenye angalau herufi 16."
  ],
  "changed": [
    "The saved queue changed in another tab. Lock and restore the latest version.",
    "Skani zilizohifadhiwa zimesasishwa kwenye kichupo kingine. Funga kisha rejesha toleo la sasa."
  ],
  "active": [
    "Event {event} · {count} queued",
    "Tukio {event} · Skani {count} zinasubiri kutumwa"
  ],
  "unknown": [
    "Could not complete the action.",
    "Hatua haikuweza kukamilika."
  ],
  "session": [
    "Sign in again or use the browser session that prepared the offline list.",
    "Ingia tena au tumia kipindi kilekile cha kivinjari kilichoandaa orodha."
  ],
  "closed": [
    "This event is closed or cannot be prepared for offline scanning.",
    "Tukio hili limefungwa au haliwezi kuandaliwa kwa skani bila intaneti."
  ],
  "invalid_request": [
    "The scanner data was not accepted. Check your input and try again.",
    "Data ya skani haikukubaliwa. Kagua taarifa ulizoingiza kisha ujaribu tena."
  ],
  "network": [
    "Could not reach UniPass. Connect to the internet and try again.",
    "UniPass haikufikiwa. Unganisha intaneti kisha ujaribu tena."
  ],
  "request_failed": [
    "Offline scanner request failed.",
    "Ombi la kichanganuzi halikufaulu."
  ],
  "restore_first": [
    "Restore and sync your existing queue, or discard it before preparing again.",
    "Rejesha na utume skani zilizohifadhiwa, au uzifute kabla ya kuandaa orodha nyingine."
  ],
  "event_required": [
    "Enter the event ID from your workspace.",
    "Weka namba ya tukio kutoka eneo lako la kazi."
  ],
  "prepared": [
    "Prepared. You can now scan offline for up to 30 minutes.",
    "Orodha iko tayari. Unaweza kuchanganua bila intaneti kwa hadi dakika 30."
  ],
  "no_queue": [
    "No unexpired scanner queue was saved on this device.",
    "Hakuna skani zilizohifadhiwa kwenye kifaa hiki ambazo bado zinaweza kutumwa."
  ],
  "restored": [
    "Saved scanner queue restored.",
    "Skani zilizohifadhiwa zimerejeshwa."
  ],
  "wrong_pass": [
    "Incorrect passphrase or damaged saved queue.",
    "Kauli ya siri si sahihi au data iliyohifadhiwa imeharibika."
  ],
  "scan_expired": [
    "The offline window expired. Sync what is queued and prepare again.",
    "Muda wa kuchanganua bila intaneti umeisha. Tuma skani zilizohifadhiwa kisha andaa orodha mpya."
  ],
  "queue_full": [
    "Sync the queue before scanning more tickets.",
    "Tuma skani zilizohifadhiwa kabla ya kuchanganua tiketi zaidi."
  ],
  "enter_ticket": [
    "Enter a complete UniPass ticket code.",
    "Weka msimbo kamili wa tiketi ya UniPass."
  ],
  "not_found": [
    "Ticket not on this list or already scanned on this device.",
    "Tiketi haipo kwenye orodha hii au imeshachanganuliwa kwenye kifaa hiki."
  ],
  "provisional": [
    "Provisional match. Scan queued for server verification.",
    "Tiketi inalingana kwa muda. Skani imehifadhiwa ili seva iithibitishe."
  ],
  "nothing_to_sync": [
    "There are no scans to sync.",
    "Hakuna skani za kutuma."
  ],
  "queue_expired": [
    "Saved queue expired.",
    "Muda wa kutuma skani zilizohifadhiwa umeisha."
  ],
  "accepted": [
    "Server accepted {accepted} of {total}.",
    "Seva imekubali skani {accepted} kati ya {total}."
  ],
  "review": [
    "Review: {conflicts}",
    "Kagua: {conflicts}"
  ],
  "no_conflicts": [
    "No conflicts in this batch.",
    "Hakuna migongano kwenye kundi hili la skani."
  ],
  "locked": [
    "Scanner locked.",
    "Kichanganuzi kimefungwa."
  ],
  "confirm_delete": [
    "Discard the stored scan list and all queued scans?",
    "Unataka kufuta orodha iliyohifadhiwa na skani zote zinazomsubiri seva?"
  ],
  "discarded": [
    "Scanner data discarded.",
    "Data ya kichanganuzi imefutwa."
  ],
  "no_photo": [
    "No ticket QR found in that image.",
    "Hakuna msimbo wa QR wa tiketi uliopatikana kwenye picha hiyo."
  ],
  "bad_photo": [
    "Could not read the photo. Paste the ticket code instead.",
    "Picha haikuweza kusomwa. Bandika msimbo wa tiketi badala yake."
  ],
  "ready": [
    "Offline app ready. To install, use your browser’s Add to Home Screen option if available.",
    "Programu iko tayari kutumika bila intaneti. Ili kuisakinisha, tumia chaguo la kuongeza kwenye skrini ya kwanza ikiwa kinapatikana kwenye kivinjari chako."
  ],
  "unavailable": [
    "Offline app unavailable. Use the scanner in your UniPass workspace.",
    "Programu ya skani bila intaneti haipatikani. Tumia kichanganuzi kwenye eneo lako la kazi la UniPass."
  ],
  "secure": [
    "Offline scanning requires a secure browser.",
    "Kuchanganua bila intaneti kunahitaji kivinjari salama."
  ],
  "bad_storage": [
    "Saved scanner data could not be opened.",
    "Data ya kichanganuzi iliyohifadhiwa haikuweza kufunguliwa."
  ],
  "status_already_used": [
    "already used",
    "imeshatumika"
  ],
  "status_cancelled": [
    "cancelled",
    "imefutwa"
  ],
  "status_expired": [
    "expired",
    "muda umeisha"
  ],
  "status_closed": [
    "event closed",
    "tukio limefungwa"
  ],
  "status_invalid": [
    "invalid",
    "si halali"
  ],
  "status_offline_window_expired": [
    "offline window expired",
    "muda wa skani bila intaneti umeisha"
  ],
  "status_other": [
    "unrecognized result",
    "tokeo lisilotambulika"
  ]
});
