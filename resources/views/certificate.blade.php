<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Attendance certificate · UniPass</title>
<style>
body { margin: 0; background: #eff6f5; color: #0f172a; font: 16px system-ui, sans-serif; }
main { margin: 2rem auto; width: min(720px, calc(100% - 4rem)); border: 2px solid #0f766e; background: white; padding: 1.3rem; text-align: center; }
article { padding: 2rem 1rem; border: 1px solid #99f6e4; }
.brand { color: #0f766e; letter-spacing: .18em; font-weight: bold; text-transform: uppercase; }
.recipient { font: 2rem Georgia, serif; margin: 1rem 0; }
a { color: #0f766e; overflow-wrap: anywhere; }
p, h1 { overflow-wrap: anywhere; }
@media print { body { background: white; } main { width: auto; margin: 0; } .screen { display: none; } }
</style>
</head>
<body>
<main>
    <article>
        <p class="brand">UniPass · {{ $certificate->issuer_name }}</p>
        <h1>Certificate of attendance</h1>
        <p>This certifies that</p>
        <p class="recipient">{{ $certificate->recipient_name }}</p>
        <p>attended <strong>{{ $certificate->event_title }}</strong><br>
            {{ \Carbon\CarbonImmutable::parse($certificate->event_date, 'UTC')->timezone('Africa/Dar_es_Salaam')->format('j F Y') }}</p>
        <p><a href="{{ route('certificate.verify', $certificate->public_code) }}" rel="noreferrer">Verify certificate code</a><br><small>{{ $certificate->public_code }}</small></p>
    </article>
    <p class="screen">To save a PDF, use your browser’s Print command and choose Save as PDF.</p>
    <a class="screen" href="/wallet">Return to ticket wallet</a>
</main>
</body>
</html>
