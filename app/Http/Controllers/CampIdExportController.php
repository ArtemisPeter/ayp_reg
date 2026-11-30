<?php

namespace App\Http\Controllers;

use App\CampId\QrCodeSvg;
use App\Models\Attendee;
use App\Models\LocalChurch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Supplies the Camp ID download, which the browser builds as one PDF per Local Church in a folder
 * per Circuit. It only reads, so downloading never marks a Camp ID as printed.
 */
class CampIdExportController extends Controller
{
    /**
     * Every Local Church with current-camp Attendees, and where its PDF goes in the ZIP.
     */
    public function index(): JsonResponse
    {
        $usedPaths = [];
        $folders = [];

        $churches = LocalChurch::with('circuit')
            ->whereHas('circuit')
            ->whereIn('id', $this->currentAttendees()->select('local_church_id'))
            ->get()
            ->sortBy(fn (LocalChurch $church) => [$church->circuit->name, $church->name])
            ->map(function (LocalChurch $church) use (&$usedPaths, &$folders): array {
                $folder = $folders[$church->circuit_id] ??= $this->unusedName($this->safeName($church->circuit->name), $usedPaths);

                return [
                    'id' => $church->id,
                    'name' => $church->name,
                    'circuit' => $church->circuit->name,
                    'colour' => $church->circuit->colour,
                    'path' => $this->unusedName("{$folder}/{$this->safeName($church->name)}", $usedPaths).'.pdf',
                ];
            })
            ->values();

        return response()->json([
            'filename' => 'camp-ids-'.now()->format('Y-m-d').'.zip',
            'churches' => $churches,
        ]);
    }

    /**
     * The Camp IDs of one Local Church: first names and QR codes, printed before or not.
     */
    public function show(LocalChurch $church, QrCodeSvg $qr): JsonResponse
    {
        $cards = $this->currentAttendees()
            ->where('local_church_id', $church->id)
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->map(fn (Attendee $attendee) => [
                'first_name' => $attendee->first_name,
                'qr' => $qr->render($attendee->qr_code),
            ]);

        return response()->json(['cards' => $cards]);
    }

    /**
     * @return Builder<Attendee>
     */
    private function currentAttendees(): Builder
    {
        return Attendee::whereHas('youthCamp', fn ($camp) => $camp->where('is_current', true));
    }

    /**
     * The name without characters that Windows does not allow in file and folder names.
     */
    private function safeName(string $name): string
    {
        $name = str_replace(['<', '>', ':', '"', '/', '\\', '|', '?', '*'], '-', $name);

        return trim(preg_replace('/[[:cntrl:]]+/u', '', $name), ' .') ?: 'Unnamed';
    }

    /**
     * Adds a number when another name already took this one, ignoring letter case as Windows does.
     *
     * @param  array<string, true>  $used
     */
    private function unusedName(string $name, array &$used): string
    {
        $candidate = $name;

        for ($number = 2; isset($used[mb_strtolower($candidate)]); $number++) {
            $candidate = "{$name} ({$number})";
        }

        $used[mb_strtolower($candidate)] = true;

        return $candidate;
    }
}
