@extends('layouts.app')

@section('title', 'Gate Log')

@section('content')
    @php($isStatus = $tab === 'status')
    @php($onlyOwnCircuit = $filterCircuits->count() === 1 && auth()->user()->role === \App\Enums\Role::CircuitPresident)
    @php($rows = $isStatus ? $people : $scans)
    @php($statusLabels = \App\Http\Controllers\GateLogController::STATUS_LABELS)
    @php($statusBadges = ['inside' => 'bg-label-success', 'outside' => 'bg-label-danger', 'not_arrived' => 'bg-label-secondary'])
    @php($tabQuery = array_filter(['circuit' => $onlyOwnCircuit ? null : $filters['circuit'], 'church' => $filters['church'], 'search' => $filters['search']], fn ($value) => $value !== null && $value !== ''))
    @php($exportQuery = request()->getQueryString() ? '?'.request()->getQueryString() : '')

    <style>
        .gate-log-tabs { display: flex; flex-wrap: wrap; gap: .5rem; margin-bottom: 1rem; }
        .gate-log-counts { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem; padding: 0 clamp(1rem, 2.4vw, 1.4rem) 1rem; }
        .gate-log-count { display: flex; flex-direction: column; gap: .1rem; padding: .75rem 1rem; border: 1px solid var(--duyog-line); border-radius: var(--duyog-radius-md); color: inherit; text-decoration: none; }
        .gate-log-count strong { font-size: 1.6rem; line-height: 1.1; font-variant-numeric: tabular-nums; }
        .gate-log-count span { font-size: .85rem; color: var(--duyog-copy-muted); }
        .gate-log-count:hover, .gate-log-count:focus-visible { border-color: var(--bs-primary); }
        .gate-log-count[aria-current="true"] { border-color: var(--bs-primary); box-shadow: inset 0 0 0 1px var(--bs-primary); }
        .gate-log-count.is-inside strong { color: var(--bs-success); }
        .gate-log-count.is-outside strong { color: var(--bs-danger); }
        .gate-log-filters { padding: 0 clamp(1rem, 2.4vw, 1.4rem) 1rem; }
        .gate-log-note { padding: 0 clamp(1rem, 2.4vw, 1.4rem) .75rem; color: var(--duyog-copy-muted); font-size: .85rem; }
        #gate_log_results { transition: opacity .15s ease; }
        #gate_log_results[aria-busy="true"] { opacity: .55; }
        @media (max-width: 767.98px) {
            .gate-log-table thead { display: none; }
            .gate-log-table, .gate-log-table tbody, .gate-log-table tr, .gate-log-table td { display: block; width: 100%; }
            .duyog-app .table.gate-log-table { min-width: 0; }
            .gate-log-table tr { padding: .7rem 1rem; border-bottom: 1px solid var(--duyog-line); }
            .table.gate-log-table > tbody > tr > td { padding: .1rem 0; border: 0; }
            .gate-log-table td .duyog-cell-sub { display: inline; margin-left: .35rem; }
            .gate-log-table td[data-label]::before { content: attr(data-label) ": "; color: var(--duyog-copy-muted); font-size: .8rem; }
            .gate-log-counts { gap: .5rem; }
            .gate-log-count { padding: .6rem .7rem; }
            .gate-log-count strong { font-size: 1.3rem; }
        }
    </style>

    @include('partials.page-head', [
        'icon' => 'bx-door-open',
        'title' => 'Gate Log',
        'text' => $onlyOwnCircuit
            ? 'Who from your Circuit is inside, outside or not yet arrived, and every gate scan of theirs.'
            : 'Who is inside, outside or not yet arrived, and every gate scan.',
    ])

    <nav class="gate-log-tabs" id="gate_log_tabs" aria-label="Gate Log views">
        <a class="btn {{ $isStatus ? 'btn-primary' : 'btn-outline-primary' }}" href="/gate/log{{ $tabQuery ? '?'.http_build_query($tabQuery) : '' }}" @if ($isStatus) aria-current="page" @endif><i class="bx bx-user-check" aria-hidden="true"></i> Status</a>
        <a class="btn {{ $isStatus ? 'btn-outline-primary' : 'btn-primary' }}" href="/gate/log?{{ http_build_query(['tab' => 'history'] + $tabQuery) }}" @unless ($isStatus) aria-current="page" @endunless><i class="bx bx-history" aria-hidden="true"></i> History</a>
    </nav>

    <div class="card">
        <div class="card-header duyog-panel-head">
            <h2 id="gate_log_heading"><i class="bx {{ $isStatus ? 'bx-user-check' : 'bx-history' }}" aria-hidden="true"></i> {{ $isStatus ? 'Gate Status' : 'Scans on '.\Carbon\CarbonImmutable::parse($filters['date'])->format('F j, Y') }}</h2>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-sm btn-outline-primary" id="gate_log_export_csv" data-base="/gate/log/export/csv" href="/gate/log/export/csv{{ $exportQuery }}"><i class="bx bx-spreadsheet" aria-hidden="true"></i> Export CSV</a>
                <a class="btn btn-sm btn-outline-primary" id="gate_log_export_pdf" data-base="/gate/log/export/pdf" href="/gate/log/export/pdf{{ $exportQuery }}" target="_blank" rel="noopener"><i class="bx bxs-file-pdf" aria-hidden="true"></i> Export PDF</a>
            </div>
        </div>

        <form method="GET" action="/gate/log" role="search" id="gate_log_form">
            @unless ($isStatus)
                <input type="hidden" name="tab" value="history">
            @endunless
            <div class="duyog-toolbar">
                <div class="duyog-search">
                    <i class="bx bx-search" aria-hidden="true"></i>
                    <input class="form-control" id="gate_log_search" name="search" type="search" value="{{ $filters['search'] }}" placeholder="Search name" aria-label="Search by name" aria-controls="gate_log_results" autocomplete="off">
                </div>
                <button class="btn btn-outline-primary" type="submit">Search</button>
                <a class="btn btn-outline-secondary" href="/gate/log{{ $isStatus ? '' : '?tab=history' }}">Clear all</a>
                <span class="duyog-panel-meta" id="gate_log_meta" aria-live="polite">Updated {{ now()->format('g:i:s A') }} · {{ number_format($rows->total()) }} {{ $isStatus ? Str::plural('person', $rows->total()) : Str::plural('scan', $rows->total()) }}</span>
            </div>
            <div class="row g-2 gate-log-filters">
                @unless ($onlyOwnCircuit)
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label small mb-1" for="gate_log_circuit">Circuit</label>
                        <select class="form-select form-select-sm" id="gate_log_circuit" name="circuit">
                            <option value="">All Circuits</option>
                            @foreach ($filterCircuits as $circuit)
                                <option value="{{ $circuit->id }}" @selected($filters['circuit'] === $circuit->id)>{{ $circuit->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endunless
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label small mb-1" for="gate_log_church">Local Church</label>
                    <select class="form-select form-select-sm" id="gate_log_church" name="church">
                        <option value="">All churches</option>
                        @foreach ($filterChurches as $church)
                            <option value="{{ $church->id }}" data-circuit="{{ $church->circuit_id }}" @selected($filters['church'] === $church->id)>{{ $church->name }}@unless ($onlyOwnCircuit) ({{ $church->circuit?->name }})@endunless</option>
                        @endforeach
                    </select>
                </div>
                @if ($isStatus)
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label small mb-1" for="gate_log_status">Status</label>
                        <select class="form-select form-select-sm" id="gate_log_status" name="status">
                            <option value="">Everyone</option>
                            @foreach ($statusLabels as $value => $label)
                                <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label small mb-1" for="gate_log_type">Type</label>
                        <select class="form-select form-select-sm" id="gate_log_type" name="type">
                            <option value="">All types</option>
                            <option value="youth" @selected($filters['type'] === 'youth')>Youth</option>
                            <option value="pastor" @selected($filters['type'] === 'pastor')>Pastors</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-4 col-xl-3">
                        <label class="form-label small mb-1" for="gate_log_sort">Order</label>
                        <select class="form-select form-select-sm" id="gate_log_sort" name="sort">
                            <option value="">Circuit, church, then name</option>
                            <option value="since" @selected($filters['sort'] === 'since')>Longest since last scan first</option>
                        </select>
                    </div>
                @else
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label small mb-1" for="gate_log_date">Date</label>
                        <input class="form-control form-control-sm" id="gate_log_date" name="date" type="date" value="{{ $filters['date'] }}">
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label small mb-1" for="gate_log_direction">IN or OUT</label>
                        <select class="form-select form-select-sm" id="gate_log_direction" name="direction">
                            <option value="">Both</option>
                            <option value="in" @selected($filters['direction'] === 'in')>IN</option>
                            <option value="out" @selected($filters['direction'] === 'out')>OUT</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label small mb-1" for="gate_log_scanned_by">Scanned by</label>
                        <select class="form-select form-select-sm" id="gate_log_scanned_by" name="scanned_by">
                            <option value="">Anyone</option>
                            @foreach ($scanners as $scanner)
                                <option value="{{ $scanner->id }}" @selected($filters['scanned_by'] === $scanner->id)>{{ $scanner->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2 d-flex align-items-end">
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" id="gate_log_flagged" name="flagged" value="1" @checked($filters['flagged'])>
                            <label class="form-check-label" for="gate_log_flagged">Flagged only</label>
                        </div>
                    </div>
                @endif
            </div>
        </form>

        <div id="gate_log_live">
            @if ($isStatus)
                <div class="gate-log-counts" role="group" aria-label="Show only">
                    @foreach ($counts as $status => $count)
                        <a class="gate-log-count is-{{ str_replace('_', '-', $status) }}" data-status="{{ $status }}" href="/gate/log?{{ http_build_query(array_filter(['circuit' => $onlyOwnCircuit ? null : $filters['circuit'], 'church' => $filters['church'], 'search' => $filters['search'], 'type' => $filters['type'], 'sort' => $filters['sort']], fn ($value) => $value !== null && $value !== '') + ['status' => $status]) }}" @if ($filters['status'] === $status) aria-current="true" @endif>
                            <strong>{{ number_format($count) }}</strong>
                            <span>{{ $statusLabels[$status] }}</span>
                        </a>
                    @endforeach
                </div>
            @endif
            <p class="gate-log-note mb-0">Refreshes every 30 seconds. Scans saved on a phone that is offline appear once it reconnects.</p>

            <div id="gate_log_results">
                @if ($rows->total() === 0)
                    <div class="duyog-empty">
                        <i class="bx {{ $isStatus ? 'bx-user-x' : 'bx-calendar-x' }}" aria-hidden="true"></i>
                        <strong>{{ $isStatus ? 'No one matches these choices' : 'No scans match these choices' }}</strong>
                        <span>{{ $isStatus ? 'Loosen a choice, or Clear all to see everyone.' : 'Try another date, loosen a choice, or Clear all.' }}</span>
                    </div>
                @elseif ($isStatus)
                    <div class="table-responsive">
                        <table class="table align-middle gate-log-table">
                            <thead><tr><th scope="col">Name</th><th scope="col">Local Church</th><th scope="col">Status</th><th scope="col">Last scan</th></tr></thead>
                            <tbody class="table-border-bottom-0">
                                @foreach ($people as $person)
                                    @php($lastScan = $person->last_scanned_at ? \Carbon\CarbonImmutable::parse($person->last_scanned_at) : null)
                                    <tr>
                                        <td>
                                            <span class="duyog-cell-strong">{{ $person->last_name }}, {{ $person->first_name }}</span>
                                            @if ($person->type === \App\Enums\AttendeeType::Pastor)
                                                <span class="duyog-cell-sub">Pastor</span>
                                            @endif
                                        </td>
                                        <td data-label="Church">{{ $person->localChurch->name }}<span class="duyog-cell-sub">{{ $person->localChurch->circuit->name }}</span></td>
                                        <td><span class="badge {{ $statusBadges[$person->gate_status] }}">{{ $statusLabels[$person->gate_status] }}</span></td>
                                        <td data-label="Last scan" class="text-nowrap">
                                            @if ($lastScan)
                                                {{ $lastScan->isToday() ? $lastScan->format('g:i A') : $lastScan->format('M j, g:i A') }}
                                                <span class="duyog-cell-sub">{{ $lastScan->diffForHumans(['parts' => 2, 'short' => true]) }}</span>
                                            @else
                                                <span class="text-muted">Never scanned</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table align-middle gate-log-table">
                            <thead><tr><th scope="col">Time</th><th scope="col">Direction</th><th scope="col">Name</th><th scope="col">Local Church</th><th scope="col">Scanned by</th><th scope="col">Note</th></tr></thead>
                            <tbody class="table-border-bottom-0">
                                @foreach ($scans as $scan)
                                    @php($attendee = $scan->attendee)
                                    <tr>
                                        <td class="text-nowrap duyog-cell-strong">{{ $scan->scanned_at->format('g:i A') }}</td>
                                        <td><span class="badge {{ $scan->direction->value === 'in' ? 'bg-label-success' : 'bg-label-danger' }}">{{ strtoupper($scan->direction->value) }}</span></td>
                                        <td>
                                            @if ($attendee)
                                                <span class="duyog-cell-strong">{{ $attendee->last_name }}, {{ $attendee->first_name }}</span>
                                                @if ($attendee->trashed())
                                                    <span class="badge bg-label-secondary">Removed attendee</span>
                                                @endif
                                            @else
                                                <span class="duyog-cell-strong">{{ $scan->manual_name }}</span>
                                                <span class="duyog-cell-sub">Entered by name</span>
                                            @endif
                                        </td>
                                        <td data-label="Church">
                                            @if ($attendee)
                                                {{ $attendee->localChurch->name }}<span class="duyog-cell-sub">{{ $attendee->localChurch->circuit->name }}</span>
                                            @else
                                                <span class="text-muted">&#8211;</span>
                                            @endif
                                        </td>
                                        <td data-label="Scanned by">{{ $scan->scannedBy?->name }}</td>
                                        <td @if ($scan->is_mismatch || $scan->message) data-label="Note" @endif>
                                            @if ($scan->is_mismatch)
                                                <span class="badge bg-label-warning">Flagged</span>
                                            @endif
                                            {{ $scan->message }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                @if ($rows->hasPages())
                    <div class="card-body pb-0">
                        {{ $rows->links('pagination::bootstrap-5') }}
                    </div>
                @endif
            </div>
        </div>
    </div>

    <script>
        (() => {
            const REFRESH_MS = 30000;
            const form = document.getElementById('gate_log_form');
            const search = document.getElementById('gate_log_search');
            const live = document.getElementById('gate_log_live');
            const meta = document.getElementById('gate_log_meta');
            const circuit = document.getElementById('gate_log_circuit');
            const church = document.getElementById('gate_log_church');
            const exports = [document.getElementById('gate_log_export_csv'), document.getElementById('gate_log_export_pdf')];
            let current = new URL(window.location.href);
            let dateChosen = current.searchParams.has('date');
            let typing = null;
            let pending = null;

            // With a Circuit chosen, the church list shows only that Circuit's churches.
            const limitChurches = () => {
                if (! circuit) {
                    return;
                }
                for (const option of church.options) {
                    option.hidden = option.value !== '' && circuit.value !== '' && option.dataset.circuit !== circuit.value;
                }
                if (church.selectedOptions[0]?.hidden) {
                    church.value = '';
                }
            };

            const formUrl = () => {
                const url = new URL(form.action, window.location.origin);
                for (const [name, value] of new FormData(form)) {
                    if (name === 'date' && ! dateChosen) {
                        continue;
                    }
                    if (String(value).trim() !== '') {
                        url.searchParams.set(name, String(value).trim());
                    }
                }
                return url;
            };

            // Fetches the page for the URL and swaps in its counts and rows, keeping the filters and scroll as they are.
            const load = async (url, { quiet = false } = {}) => {
                if (quiet && pending) {
                    return;
                }
                pending?.abort();
                current = url;
                const controller = new AbortController();
                pending = controller;
                // A request that never answers is given up after 20 seconds so the 30-second refresh can carry on.
                const giveUp = setTimeout(() => controller.abort(), 20000);
                if (! quiet) {
                    live.querySelector('#gate_log_results').setAttribute('aria-busy', 'true');
                }

                try {
                    const response = await fetch(url, { signal: controller.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                    if (response.redirected || response.status === 401 || response.status === 419) {
                        meta.textContent = 'You were signed out. Reload the page to sign in again.';
                        clearInterval(refresher);
                        return;
                    }
                    if (! response.ok) {
                        throw new Error(response.statusText);
                    }

                    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                    for (const id of ['gate_log_live', 'gate_log_tabs', 'gate_log_heading']) {
                        document.getElementById(id).innerHTML = page.getElementById(id).innerHTML;
                    }
                    meta.textContent = page.getElementById('gate_log_meta').textContent.trim();
                    const date = document.getElementById('gate_log_date');
                    if (date && document.activeElement !== date) {
                        date.value = page.getElementById('gate_log_date').value;
                    }
                    exports.forEach((link) => link.href = link.dataset.base + url.search);
                    history.replaceState(null, '', url);
                } catch (error) {
                    if (error.name !== 'AbortError' || pending === controller) {
                        meta.textContent = 'Could not refresh. Retrying in 30 seconds.';
                    }
                } finally {
                    clearTimeout(giveUp);
                    if (pending === controller) {
                        pending = null;
                        live.querySelector('#gate_log_results')?.removeAttribute('aria-busy');
                    }
                }
            };

            search.addEventListener('input', () => {
                clearTimeout(typing);
                typing = setTimeout(() => load(formUrl()), 300);
            });

            form.addEventListener('change', (event) => {
                if (event.target.id === 'gate_log_date') {
                    dateChosen = event.target.value !== '';
                }
                if (event.target === circuit) {
                    limitChurches();
                }
                if (event.target !== search) {
                    load(formUrl());
                }
            });

            form.addEventListener('submit', (event) => {
                event.preventDefault();
                clearTimeout(typing);
                load(formUrl());
            });

            // Counts and page links reload in place instead of leaving the page.
            live.addEventListener('click', (event) => {
                const link = event.target.closest('a.gate-log-count, .pagination a');
                if (! link) {
                    return;
                }
                event.preventDefault();
                const url = new URL(link.href);
                if (link.dataset.status) {
                    const status = document.getElementById('gate_log_status');
                    const isActive = link.getAttribute('aria-current') === 'true';
                    status.value = isActive ? '' : link.dataset.status;
                    load(formUrl());
                    return;
                }
                load(url).then(() => live.scrollIntoView({ block: 'start', behavior: 'smooth' }));
            });

            const refresher = setInterval(() => {
                if (document.visibilityState === 'visible') {
                    load(current, { quiet: true });
                }
            }, REFRESH_MS);

            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'visible') {
                    load(current, { quiet: true });
                }
            });

            limitChurches();
        })();
    </script>
@endsection
