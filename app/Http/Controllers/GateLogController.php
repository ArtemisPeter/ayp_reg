<?php

namespace App\Http\Controllers;

use App\Enums\AttendeeType;
use App\Enums\GateDirection;
use App\Enums\Role;
use App\Gate\GateLog;
use App\Models\Attendee;
use App\Models\Circuit;
use App\Models\GateScan;
use App\Models\LocalChurch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Gate Log: who is inside, outside or not arrived, and every Gate Scan.
 * A Circuit President sees only their own Circuit.
 */
class GateLogController extends Controller
{
    private const PER_PAGE = 50;

    public const STATUS_LABELS = ['inside' => 'Inside', 'outside' => 'Outside', 'not_arrived' => 'Not arrived'];

    public function index(Request $request, GateLog $log)
    {
        $tab = $this->isHistory($request) ? 'history' : 'status';
        $circuitId = $this->circuitPresidentCircuitId($request);
        $shared = [];

        if ($tab === 'history') {
            $filters = $this->historyFilters($request);
            $shared = ['scans' => $log->history($filters)->paginate(self::PER_PAGE)->withQueryString(), 'scanners' => $this->scanners()];
        } else {
            $filters = $this->statusFilters($request);
            $shared = ['people' => $log->people($filters)->with('localChurch.circuit')->paginate(self::PER_PAGE)->withQueryString(), 'counts' => $log->counts($filters)];
        }

        return view('gate.log', $shared + [
            'tab' => $tab,
            'filters' => $filters,
            'filterCircuits' => Circuit::orderBy('name')->when($circuitId !== null, fn ($query) => $query->whereKey($circuitId))->get(),
            'filterChurches' => LocalChurch::with('circuit')
                ->when($circuitId !== null, fn ($query) => $query->where('circuit_id', $circuitId))
                ->orderBy('name')
                ->get()
                ->sortBy('circuit.name'),
        ]);
    }

    /**
     * Downloads what the chosen tab shows, with the same choices, as a CSV file.
     */
    public function exportCsv(Request $request, GateLog $log): StreamedResponse
    {
        if ($this->isHistory($request)) {
            $filters = $this->historyFilters($request);
            $header = ['Time', 'Direction', 'Last Name', 'First Name', 'Local Church', 'Circuit', 'Scanned By', 'Flagged', 'Note'];
            $rows = $log->history($filters)->lazy()->map(fn (GateScan $scan) => [
                $scan->scanned_at->format('Y-m-d H:i'),
                strtoupper($scan->direction->value),
                $scan->attendee?->last_name ?? (string) $scan->manual_name,
                (string) $scan->attendee?->first_name,
                (string) $scan->attendee?->localChurch->name,
                (string) $scan->attendee?->localChurch->circuit->name,
                (string) $scan->scannedBy?->name,
                $scan->is_mismatch ? 'Yes' : 'No',
                implode(' ', array_filter([$scan->attendee?->trashed() ? 'Removed attendee.' : null, $scan->message ?? ($scan->attendee === null ? 'Entered by name' : null)])),
            ]);
            $filename = "gate-scans-{$filters['date']}.csv";
        } else {
            $header = ['Last Name', 'First Name', 'Local Church', 'Circuit', 'Type', 'Status', 'Last Scan'];
            $rows = $log->people($this->statusFilters($request))->with('localChurch.circuit')->lazy()->map(fn (Attendee $person) => [
                $person->last_name,
                $person->first_name,
                $person->localChurch->name,
                $person->localChurch->circuit->name,
                ucfirst($person->type->value),
                self::STATUS_LABELS[$person->gate_status],
                $person->last_scanned_at ? CarbonImmutable::parse($person->last_scanned_at)->format('Y-m-d H:i') : '',
            ]);
            $filename = 'gate-status-'.now()->toDateString().'.csv';
        }

        return response()->streamDownload(function () use ($header, $rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, escape: '');
            foreach ($rows as $row) {
                fputcsv($out, array_map($this->safeForSpreadsheet(...), $row), escape: '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * A print-ready page of what the chosen tab shows, saved as a PDF from the browser's print dialog.
     */
    public function exportPdf(Request $request, GateLog $log)
    {
        if ($this->isHistory($request)) {
            $filters = $this->historyFilters($request);
            $rows = $log->history($filters)->get();
        } else {
            $filters = $this->statusFilters($request);
            $rows = $log->people($filters)->with('localChurch.circuit')->get();
        }

        return view('gate.log-print', [
            'tab' => $this->isHistory($request) ? 'history' : 'status',
            'filters' => $filters,
            'rows' => $rows,
            'statusLabels' => self::STATUS_LABELS,
            'filterSummary' => $this->filterSummary($filters),
        ]);
    }

    private function isHistory(Request $request): bool
    {
        return $this->text($request, 'tab') === 'history';
    }

    /**
     * The chosen filters in words, for the heading of the printed page.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, string>
     */
    private function filterSummary(array $filters): array
    {
        return array_values(array_filter([
            $filters['circuit'] ? $this->labelled('Circuit', Circuit::find($filters['circuit'])?->name) : null,
            $filters['church'] ? $this->labelled('Local Church', LocalChurch::when($filters['circuit'] !== null, fn ($query) => $query->where('circuit_id', $filters['circuit']))->find($filters['church'])?->name) : null,
            ($filters['status'] ?? null) ? 'Status: '.self::STATUS_LABELS[$filters['status']] : null,
            ($filters['type'] ?? null) ? 'Type: '.($filters['type'] === 'pastor' ? 'Pastors' : 'Youth') : null,
            ($filters['direction'] ?? null) ? 'Direction: '.strtoupper($filters['direction']) : null,
            ($filters['scanned_by'] ?? null) ? $this->labelled('Scanned by', $this->scanners()->find($filters['scanned_by'])?->name) : null,
            ($filters['flagged'] ?? false) ? 'Flagged only' : null,
            ($filters['sort'] ?? null) === 'since' ? 'Longest since last scan first' : null,
            $filters['search'] !== '' ? "Search: \"{$filters['search']}\"" : null,
        ]));
    }

    private function labelled(string $label, ?string $value): ?string
    {
        return "{$label}: ".($value ?? 'not in your choices');
    }

    /**
     * Stops a spreadsheet from running a cell that starts like a formula.
     */
    private function safeForSpreadsheet(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * The Status tab's filters, with anything unrecognised dropped.
     *
     * @return array{circuit: ?int, church: ?int, search: string, status: ?string, type: ?string, sort: ?string}
     */
    private function statusFilters(Request $request): array
    {
        return $this->sharedFilters($request) + [
            'status' => $this->choice($request, 'status', GateLog::STATUSES),
            'type' => $this->choice($request, 'type', array_column(AttendeeType::cases(), 'value')),
            'sort' => $this->choice($request, 'sort', ['since']),
        ];
    }

    /**
     * The History tab's filters, with anything unrecognised dropped. The day defaults to today.
     *
     * @return array{circuit: ?int, church: ?int, search: string, direction: ?string, date: string, scanned_by: ?int, flagged: bool}
     */
    private function historyFilters(Request $request): array
    {
        $date = $this->text($request, 'date');
        $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));

        return $this->sharedFilters($request) + [
            'direction' => $this->choice($request, 'direction', array_column(GateDirection::cases(), 'value')),
            'date' => $validDate ? $date : now()->toDateString(),
            'scanned_by' => $this->id($request, 'scanned_by'),
            'flagged' => $this->text($request, 'flagged') === '1',
        ];
    }

    /**
     * Filters both tabs share. A Circuit President's Circuit always replaces whatever Circuit was asked for.
     *
     * @return array{circuit: ?int, church: ?int, search: string}
     */
    private function sharedFilters(Request $request): array
    {
        return [
            'circuit' => $this->circuitPresidentCircuitId($request) ?? $this->id($request, 'circuit'),
            'church' => $this->id($request, 'church'),
            'search' => trim($this->text($request, 'search')),
        ];
    }

    /**
     * @param  array<int, string>  $allowed
     */
    private function choice(Request $request, string $key, array $allowed): ?string
    {
        return in_array($request->query($key), $allowed, true) ? $request->query($key) : null;
    }

    private function id(Request $request, string $key): ?int
    {
        $value = $this->text($request, $key);

        return ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * A query-string value as text; a list of values counts as nothing chosen.
     */
    private function text(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }

    /**
     * Accounts that can scan at the gate, for the "Scanned by" choice.
     *
     * @return Collection<int, User>
     */
    private function scanners(): Collection
    {
        return User::whereIn('role', [Role::Security, Role::Admin])->orderBy('name')->get(['id', 'name']);
    }

    /**
     * The Circuit a Circuit President is limited to, or null for staff who see every Circuit.
     * A Circuit President with no Circuit gets 0, which matches no one.
     */
    private function circuitPresidentCircuitId(Request $request): ?int
    {
        return $request->user()->role === Role::CircuitPresident ? (int) $request->user()->circuit_id : null;
    }
}
