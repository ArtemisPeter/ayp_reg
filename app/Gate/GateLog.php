<?php

namespace App\Gate;

use App\Models\Attendee;
use App\Models\GateScan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Reads the Gate Log: each Attendee's Gate Status and the history of Gate Scans.
 */
class GateLog
{
    public const STATUSES = ['inside', 'outside', 'not_arrived'];

    /**
     * Current-camp Attendees, each with `gate_status` (inside, outside or not_arrived) and
     * `last_scanned_at`, taken from their most recent Gate Scan that was not removed in review.
     *
     * @param  array{circuit: ?int, church: ?int, search: string, status: ?string, type: ?string, sort: ?string}  $filters
     * @return Builder<Attendee>
     */
    public function people(array $filters): Builder
    {
        $query = $this->peopleBefore($filters)
            ->select('attendees.*')
            ->selectRaw("case last_scan.direction when 'in' then 'inside' when 'out' then 'outside' else 'not_arrived' end as gate_status")
            ->selectRaw('last_scan.scanned_at as last_scanned_at')
            ->when($filters['status'], fn ($query, string $status) => match ($status) {
                'inside' => $query->where('last_scan.direction', 'in'),
                'outside' => $query->where('last_scan.direction', 'out'),
                default => $query->whereNull('last_scan.id'),
            });

        if ($filters['sort'] === 'since') {
            $query->orderByRaw('last_scan.scanned_at is null')->orderBy('last_scan.scanned_at');
        }

        return $query
            ->orderBy('circuits.name')
            ->orderBy('local_churches.name')
            ->orderBy('attendees.last_name')
            ->orderBy('attendees.first_name')
            ->orderBy('attendees.id');
    }

    /**
     * How many of the people the other filters leave are inside, outside and not arrived.
     *
     * @param  array{circuit: ?int, church: ?int, search: string, status: ?string, type: ?string, sort: ?string}  $filters
     * @return array{inside: int, outside: int, not_arrived: int}
     */
    public function counts(array $filters): array
    {
        $row = $this->peopleBefore($filters)
            ->toBase()
            ->selectRaw("count(case when last_scan.direction = 'in' then 1 end) as inside")
            ->selectRaw("count(case when last_scan.direction = 'out' then 1 end) as outside")
            ->selectRaw('count(case when last_scan.id is null then 1 end) as not_arrived')
            ->first();

        return ['inside' => (int) $row->inside, 'outside' => (int) $row->outside, 'not_arrived' => (int) $row->not_arrived];
    }

    /**
     * Gate Scans of one day, newest first, leaving out scans removed in review. Scans typed by name
     * belong to no Circuit, so choosing a Circuit or Local Church leaves them out.
     *
     * @param  array{circuit: ?int, church: ?int, search: string, direction: ?string, date: string, scanned_by: ?int, flagged: bool}  $filters
     * @return Builder<GateScan>
     */
    public function history(array $filters): Builder
    {
        $day = CarbonImmutable::parse($filters['date'], config('app.timezone'));
        $byChurch = $filters['circuit'] !== null || $filters['church'] !== null;

        return GateScan::with(['attendee' => fn ($attendee) => $attendee->withTrashed()->with('localChurch.circuit'), 'scannedBy'])
            ->whereBetween('scanned_at', [$day->startOfDay(), $day->endOfDay()])
            ->where(fn ($scans) => $scans
                ->whereHas('attendee', fn ($attendee) => $attendee
                    ->withTrashed()
                    ->whereHas('youthCamp', fn ($camp) => $camp->where('is_current', true))
                    ->when($filters['circuit'] !== null, fn ($query) => $query->whereHas('localChurch', fn ($church) => $church->where('circuit_id', $filters['circuit'])))
                    ->when($filters['church'], fn ($query, int $id) => $query->where('local_church_id', $id))
                    ->tap(fn ($query) => $this->matchingName($query, $filters['search'], ['first_name', 'middle_name', 'last_name'])))
                ->when(! $byChurch, fn ($query) => $query->orWhere(fn ($typed) => $typed
                    ->whereNull('attendee_id')
                    ->tap(fn ($query) => $this->matchingName($query, $filters['search'], ['manual_name'])))))
            ->when($filters['direction'], fn ($query, string $direction) => $query->where('direction', $direction))
            ->when($filters['scanned_by'], fn ($query, int $id) => $query->where('scanned_by', $id))
            ->when($filters['flagged'], fn ($query) => $query->where('is_mismatch', true))
            ->orderByDesc('scanned_at')
            ->orderByDesc('id');
    }

    /**
     * Current-camp Attendees narrowed by every filter except their Gate Status, joined to their last scan.
     *
     * @param  array{circuit: ?int, church: ?int, search: string, status: ?string, type: ?string, sort: ?string}  $filters
     * @return Builder<Attendee>
     */
    private function peopleBefore(array $filters): Builder
    {
        return Attendee::query()
            ->whereHas('youthCamp', fn ($camp) => $camp->where('is_current', true))
            ->join('local_churches', 'local_churches.id', '=', 'attendees.local_church_id')
            ->join('circuits', 'circuits.id', '=', 'local_churches.circuit_id')
            ->leftJoinSub($this->lastScanIds(), 'last_scan_ids', 'last_scan_ids.attendee_id', '=', 'attendees.id')
            ->leftJoin('gate_scans as last_scan', 'last_scan.id', '=', 'last_scan_ids.id')
            ->when($filters['circuit'] !== null, fn ($query) => $query->where('local_churches.circuit_id', $filters['circuit']))
            ->when($filters['church'], fn ($query, int $id) => $query->where('attendees.local_church_id', $id))
            ->when($filters['type'], fn ($query, string $type) => $query->where('attendees.type', $type))
            ->tap(fn ($query) => $this->matchingName($query, $filters['search'], ['attendees.first_name', 'attendees.middle_name', 'attendees.last_name']));
    }

    /**
     * The id of each Attendee's most recent Gate Scan that was not removed in review; of two scans at
     * the same moment, the one recorded later. Worked out once for everyone rather than per Attendee.
     */
    private function lastScanIds(): QueryBuilder
    {
        $latestTimes = DB::table('gate_scans')
            ->whereNull('deleted_at')
            ->whereNotNull('attendee_id')
            ->groupBy('attendee_id')
            ->select('attendee_id')
            ->selectRaw('max(scanned_at) as scanned_at');

        return DB::table('gate_scans as scan')
            ->joinSub($latestTimes, 'latest', fn (JoinClause $join) => $join
                ->on('latest.attendee_id', '=', 'scan.attendee_id')
                ->on('latest.scanned_at', '=', 'scan.scanned_at'))
            ->whereNull('scan.deleted_at')
            ->groupBy('scan.attendee_id')
            ->select('scan.attendee_id')
            ->selectRaw('max(scan.id) as id');
    }

    /**
     * Every word of the search must appear in one of the name columns.
     *
     * @param  array<int, string>  $columns
     */
    private function matchingName(Builder $query, string $search, array $columns): void
    {
        foreach (preg_split('/\\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%'.addcslashes($word, '%_\\\\').'%';
            $query->where(function ($match) use ($columns, $like): void {
                foreach ($columns as $column) {
                    $match->orWhere($column, 'like', $like);
                }
            });
        }
    }
}
