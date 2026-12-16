<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('UniPass admission ticket') }}</title>
    <style>
        @page { margin: 190pt 32pt 30pt; }
        body { color: #0f172a; font: 10pt "DejaVu Sans", sans-serif; }
        h1 { font-size: 18pt; margin: 4pt 0 12pt; word-wrap: break-word; }
        p { margin: 6pt 0; word-wrap: break-word; }
        .eyebrow { color: #115e59; font-weight: bold; }
    </style>
</head>
<body>
    <p class="eyebrow">{{ __('UniPass admission ticket') }}</p>
    <h1>{{ $event->title }}</h1>
    <p>{{ $event->venue ?: __('Campus') }} · {{ $event->starts_at->copy()->timezone('Africa/Dar_es_Salaam')->format('d/m/Y H:i') }} EAT</p>
    @if ($seat)
        <p>{{ __('Assigned seat: :seat', ['seat' => $seat]) }}</p>
    @endif
    <p>{{ __('Ticket reference: :reference', ['reference' => $ticket->public_id]) }}</p>
    <p>{{ __('Keep this ticket private. It admits one person only; the QR must pass verification at the gate.') }}</p>
</body>
</html>
