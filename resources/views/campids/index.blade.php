@extends('layouts.app')

@section('title', 'Camp IDs')

@section('content')
    @php($waitingTotal = $circuits->sum('pending_count'))

    @include('partials.page-head', [
        'icon' => 'bx-id-card',
        'title' => 'Camp IDs',
        'text' => 'Print Camp IDs for a whole Circuit, or open "Print by Local Church" to print one church at a time. Viewing a page never marks anything as printed.',
    ])

    <ol class="duyog-steps-inline mb-4">
        <li>Print the fronts for a Circuit or a Local Church.</li>
        <li>Print the backs, double-sided, flipping on the long edge.</li>
        <li>Only when both sides came out right, use "Mark as printed" at the top of the fronts page.</li>
    </ol>

    <div class="card mb-4">
        <div class="card-header duyog-panel-head">
            <h2><i class="bx bx-archive" aria-hidden="true"></i> Generate all Camp IDs</h2>
        </div>
        <div class="card-body">
            <p class="duyog-panel-note">Downloads one ZIP with a folder per Circuit and a PDF per Local Church. It includes everyone in the current camp, even Camp IDs already printed, and never marks anything as printed. Pages alternate front and back: print double-sided at actual size, flipping on the long edge.</p>
            <button class="btn btn-primary" id="camp_id_export" type="button" data-url="/camp-ids/export" data-front="{{ asset('images/camp-id/front.jpg') }}" data-back="{{ asset('images/camp-id/back.jpg') }}"><i class="bx bx-download" aria-hidden="true"></i> Generate all Camp IDs</button>
            <p class="mb-0 mt-3" id="camp_id_export_status" role="status"></p>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header duyog-panel-head">
            <h2><i class="bx bx-qr" aria-hidden="true"></i> QR stickers</h2>
        </div>
        <div class="card-body">
            <p class="duyog-panel-note">Prints QR codes with full name and Local Church, 35 to an A4 page, to cut out along the guide lines. Every choice is optional: leave them all open for everyone in the current camp. Stickers are marked as printed only when you say so, separately from Camp IDs.</p>
            <form class="row g-3 align-items-end" id="sticker_form" method="GET" action="/qr-stickers" target="_blank">
                <div class="col-sm-6 col-xl-3">
                    <label class="form-label" for="sticker_circuit">Circuit</label>
                    <select class="form-select" id="sticker_circuit" name="circuit">
                        <option value="">All Circuits</option>
                        @foreach ($circuits as $circuit)
                            <option value="{{ $circuit->id }}">{{ $circuit->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <label class="form-label" for="sticker_church">Local Church</label>
                    <select class="form-select" id="sticker_church" name="church">
                        <option value="">All churches</option>
                        @foreach ($stickerChurches as $church)
                            <option value="{{ $church->id }}" data-circuit="{{ $church->circuit_id }}">{{ $church->name }} ({{ $church->circuit?->name }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <label class="form-label" for="sticker_registration">Registration</label>
                    <select class="form-select" id="sticker_registration" name="registration">
                        <option value="">Both types</option>
                        <option value="pre_registration">Pre-Registration</option>
                        <option value="on_site">On-Site</option>
                    </select>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <label class="form-label" for="sticker_status">Print status</label>
                    <select class="form-select" id="sticker_status" name="status">
                        <option value="pending">Only not yet printed</option>
                        <option value="all">Everyone</option>
                    </select>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit"><i class="bx bx-printer" aria-hidden="true"></i> Print stickers</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header duyog-panel-head">
            <h2><i class="bx bx-printer" aria-hidden="true"></i> Camp IDs waiting to be printed</h2>
            <span class="duyog-panel-meta">{{ number_format($waitingTotal) }} waiting</span>
        </div>
        @if ($circuits->isEmpty())
            <div class="duyog-empty">
                <i class="bx bx-buildings" aria-hidden="true"></i>
                <strong>No Circuits yet</strong>
                <span>Circuits appear here once an administrator adds them.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th scope="col">Circuit</th><th scope="col">Colour</th><th scope="col">Waiting</th><th scope="col"><span class="visually-hidden">Print</span></th></tr></thead>
                    <tbody class="table-border-bottom-0">
                        @foreach ($circuits as $circuit)
                            <tr>
                                <td class="duyog-cell-strong">{{ $circuit->name }}</td>
                                <td><span class="duyog-swatch" style="--swatch: {{ $circuit->colour }}">{{ $circuit->colour }}</span></td>
                                <td>
                                    @if ($circuit->pending_count > 0)
                                        <span class="badge bg-label-warning">{{ $circuit->pending_count }}</span>
                                    @else
                                        <span class="badge bg-label-success"><i class="bx bx-check" aria-hidden="true"></i> {{ $circuit->pending_count }}</span>
                                    @endif
                                </td>
                                <td class="text-nowrap text-end">
                                    @if ($circuit->pending_count > 0)
                                        <span class="duyog-row-actions">
                                            <a class="btn btn-sm btn-outline-primary" target="_blank" href="/camp-ids/{{ $circuit->id }}/fronts"><i class="bx bx-printer" aria-hidden="true"></i> Fronts</a>
                                            <a class="btn btn-sm btn-outline-primary" target="_blank" href="/camp-ids/{{ $circuit->id }}/backs"><i class="bx bx-printer" aria-hidden="true"></i> Backs</a>
                                        </span>
                                    @endif
                                </td>
                            </tr>
                            @php($pendingChurches = $churchesByCircuit->get($circuit->id, collect()))
                            @if ($pendingChurches->isNotEmpty())
                                <tr>
                                    <td colspan="4" class="pt-0">
                                        <details class="duyog-church-print">
                                            <summary>Print by Local Church <span class="text-muted">({{ $pendingChurches->count() }} {{ Str::plural('church', $pendingChurches->count()) }} waiting)</span></summary>
                                            <ul class="list-unstyled mb-0 mt-2">
                                                @foreach ($pendingChurches as $church)
                                                    <li class="d-flex flex-wrap align-items-center gap-2 py-1 border-top">
                                                        <span class="me-auto">{{ $church->name }} <span class="badge bg-label-warning ms-1">{{ $church->pending_count }}</span></span>
                                                        <span class="duyog-row-actions">
                                                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="/camp-ids/{{ $circuit->id }}/fronts?church={{ $church->id }}" aria-label="Print fronts for {{ $church->name }}"><i class="bx bx-printer" aria-hidden="true"></i> Fronts</a>
                                                            <a class="btn btn-sm btn-outline-secondary" target="_blank" href="/camp-ids/{{ $circuit->id }}/backs?church={{ $church->id }}" aria-label="Print backs for {{ $church->name }}"><i class="bx bx-printer" aria-hidden="true"></i> Backs</a>
                                                        </span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    {{-- The version makes browsers fetch a changed script at once; the live site caches scripts for a week. --}}
    <script src="{{ asset('js/camp-id-export.js') }}?v={{ substr((string) md5_file(public_path('js/camp-id-export.js')), 0, 10) }}"></script>
    <script>
        (() => {
            const circuit = document.getElementById('sticker_circuit');
            const church = document.getElementById('sticker_church');

            // With a Circuit chosen, the church list shows only that Circuit's churches.
            const limitChurches = () => {
                for (const option of church.options) {
                    option.hidden = option.value !== '' && circuit.value !== '' && option.dataset.circuit !== circuit.value;
                }
                if (church.selectedOptions[0]?.hidden) {
                    church.value = '';
                }
            };

            circuit.addEventListener('change', limitChurches);
            window.addEventListener('pageshow', limitChurches);
        })();
    </script>
@endsection
