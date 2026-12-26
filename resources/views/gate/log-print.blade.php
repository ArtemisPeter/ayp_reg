<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('partials.favicon')
    <title>Gate {{ $tab === 'status' ? 'Status' : 'Scans' }} {{ now()->format('Y-m-d') }}</title>
    <style>
        @page { size: A4 landscape; margin: 12mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: "Public Sans", "Segoe UI", Arial, sans-serif; font-size: 10pt; color: #1f1830; background: #fff; }
        .toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; padding: 12px 16px; background: #f4eefa; border-bottom: 1px solid #ddd0ea; }
        .toolbar button, .toolbar a { font: inherit; padding: 8px 14px; border-radius: 6px; border: 1px solid #4a1d6e; background: #4a1d6e; color: #fff; cursor: pointer; text-decoration: none; }
        .toolbar a { background: #fff; color: #4a1d6e; }
        .toolbar span { color: #5d5470; }
        main { padding: 16px; }
        header { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; border-bottom: 2px solid #4a1d6e; padding-bottom: 8px; margin-bottom: 10px; }
        h1 { margin: 0; font-size: 16pt; color: #4a1d6e; }
        .sub { margin: 2px 0 0; color: #5d5470; }
        .filters { margin: 0 0 10px; color: #5d5470; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 5px 6px; border-bottom: 1px solid #e3dcec; text-align: left; vertical-align: top; }
        th { background: #4a1d6e; color: #fff; font-weight: 600; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        tbody tr:nth-child(even) td { background: #faf7fd; }
        td.num { color: #8a819c; width: 3em; }
        .muted { color: #8a819c; }
        .empty { padding: 24px; text-align: center; color: #5d5470; }
        @media print {
            .toolbar { display: none; }
            main { padding: 0; }
            th { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            tbody tr:nth-child(even) td { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Save as PDF / Print</button>
        <a href="javascript:history.length > 1 ? history.back() : window.close()">Back</a>
        <span>In the print window, choose <strong>Save as PDF</strong> as the destination.</span>
    </div>
    <main>
        <header>
            <div>
                <h1>{{ $tab === 'status' ? 'Gate Status' : 'Gate Scans' }}</h1>
                <p class="sub">{{ $tab === 'status' ? 'As of '.now()->format('F j, Y g:i A') : \Carbon\CarbonImmutable::parse($filters['date'])->format('F j, Y') }}</p>
            </div>
            <div class="sub">{{ number_format($rows->count()) }} {{ $tab === 'status' ? str('person')->plural($rows->count()) : str('scan')->plural($rows->count()) }} · Printed {{ now()->format('F j, Y g:i A') }}</div>
        </header>

        <p class="filters">{{ $filterSummary === [] ? ($tab === 'status' ? 'Everyone in the current camp' : 'Every scan of the day') : implode(' · ', $filterSummary) }}</p>

        @if ($rows->isEmpty())
            <p class="empty">Nothing matches these choices.</p>
        @elseif ($tab === 'status')
            <table>
                <thead>
                    <tr><th>#</th><th>Name</th><th>Local Church</th><th>Circuit</th><th>Type</th><th>Status</th><th>Last Scan</th></tr>
                </thead>
                <tbody>
                    @foreach ($rows as $person)
                        <tr>
                            <td class="num">{{ $loop->iteration }}</td>
                            <td>{{ $person->last_name }}, {{ $person->first_name }}</td>
                            <td>{{ $person->localChurch->name }}</td>
                            <td>{{ $person->localChurch->circuit->name }}</td>
                            <td>{{ ucfirst($person->type->value) }}</td>
                            <td>{{ $statusLabels[$person->gate_status] }}</td>
                            <td>{{ $person->last_scanned_at ? \Carbon\CarbonImmutable::parse($person->last_scanned_at)->format('M j, g:i A') : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <table>
                <thead>
                    <tr><th>#</th><th>Time</th><th>Direction</th><th>Name</th><th>Local Church</th><th>Circuit</th><th>Scanned By</th><th>Note</th></tr>
                </thead>
                <tbody>
                    @foreach ($rows as $scan)
                        <tr>
                            <td class="num">{{ $loop->iteration }}</td>
                            <td>{{ $scan->scanned_at->format('g:i A') }}</td>
                            <td>{{ strtoupper($scan->direction->value) }}</td>
                            <td>{{ $scan->attendee ? $scan->attendee->last_name.', '.$scan->attendee->first_name : $scan->manual_name }}</td>
                            <td>{{ $scan->attendee?->localChurch->name }}</td>
                            <td>{{ $scan->attendee?->localChurch->circuit->name }}</td>
                            <td>{{ $scan->scannedBy?->name }}</td>
                            <td>{{ $scan->attendee?->trashed() ? 'Removed attendee. ' : '' }}{{ $scan->is_mismatch ? 'Flagged. ' : '' }}{{ $scan->message ?? ($scan->attendee ? '' : 'Entered by name') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </main>
    <script>
        window.addEventListener('load', () => setTimeout(() => window.print(), 300));
    </script>
</body>
</html>
