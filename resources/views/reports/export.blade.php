<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $title }}</title>
<style>
body { font: 10pt "DejaVu Sans", sans-serif; color: #0f172a; }
h1 { font-size: 18pt; }
table { width: 100%; border-collapse: collapse; }
td, th { border: 1px solid #cbd5e1; padding: .35em; text-align: left; vertical-align: top; overflow-wrap: break-word; }
th { background: #f1f5f9; }
tr { page-break-inside: avoid; }
</style></head>
<body><h1>{{ $title }}</h1>
<table aria-label="Summary and event activity">
@foreach ($rows as $row)
<tr>
@foreach ($row as $value)
@if ($loop->parent->first || in_array($row[0], ['Metric', 'Event'], true))
<th scope="col">{{ $value }}</th>
@else
<td>{{ $value }}</td>
@endif
@endforeach
</tr>
@endforeach
</table>
</body></html>
