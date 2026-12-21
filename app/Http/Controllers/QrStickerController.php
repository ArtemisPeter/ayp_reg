<?php

namespace App\Http\Controllers;

use App\CampId\QrCodeSvg;
use App\Enums\RegistrationType;
use App\Models\Attendee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Prints QR Stickers: an Attendee's QR code with their full name and Local Church.
 */
class QrStickerController extends Controller
{
    private const CODES_PER_REQUEST = 100;

    private const MARK_CHUNK = 1000;

    public function index(Request $request)
    {
        $choices = $request->validate([
            'circuit' => ['nullable', 'integer', Rule::exists('circuits', 'id')],
            'church' => ['nullable', 'integer', Rule::exists('local_churches', 'id')],
            'registration' => ['nullable', Rule::enum(RegistrationType::class)],
            'status' => ['nullable', 'in:pending,all'],
        ]);

        $attendees = $this->currentAttendees()
            ->with('localChurch')
            ->join('local_churches', 'local_churches.id', '=', 'attendees.local_church_id')
            ->join('circuits', 'circuits.id', '=', 'local_churches.circuit_id')
            ->when($choices['circuit'] ?? null, fn ($query, $id) => $query->where('local_churches.circuit_id', $id))
            ->when($choices['church'] ?? null, fn ($query, $id) => $query->where('attendees.local_church_id', $id))
            ->when($choices['registration'] ?? null, fn ($query, $type) => $query->where('attendees.registration_type', $type))
            ->when(($choices['status'] ?? 'pending') === 'pending', fn ($query) => $query->whereNull('attendees.sticker_printed_at'))
            ->orderBy('circuits.name')
            ->orderBy('local_churches.name')
            ->orderBy('attendees.last_name')
            ->orderBy('attendees.first_name')
            ->orderBy('attendees.id')
            ->select('attendees.*')
            ->get();

        return view('campids.stickers', [
            'attendees' => $attendees,
            'stickers' => $attendees->map(fn (Attendee $attendee) => $attendee->id.':'.$this->fingerprint($attendee))->implode(','),
        ]);
    }

    /**
     * The QR codes of up to one batch of Attendees. The page asks for them in batches because drawing
     * thousands in one request takes longer than the server allows.
     */
    public function codes(Request $request, QrCodeSvg $qr): JsonResponse
    {
        $ids = explode(',', $request->validate(['ids' => ['required', 'string', 'regex:/^\d+(,\d+)*$/']])['ids']);
        abort_if(count($ids) > self::CODES_PER_REQUEST, 422, 'Too many QR codes requested at once.');

        $codes = $this->currentAttendees()
            ->whereKey($ids)
            ->pluck('qr_code', 'id')
            ->map(fn (string $code) => $qr->render($code));

        return response()->json(['codes' => (object) $codes->all()]);
    }

    /**
     * Marks the stickers of one print. They arrive as a single "id:fingerprint,..." field because PHP
     * drops form fields past max_input_vars, and anyone whose sticker text has changed since is skipped.
     */
    public function markPrinted(Request $request): RedirectResponse
    {
        $stickers = $request->validate(['stickers' => ['required', 'string']])['stickers'];

        $printed = collect(explode(',', $stickers))
            ->map(fn (string $sticker) => explode(':', $sticker, 2))
            ->filter(fn (array $sticker) => count($sticker) === 2 && ctype_digit($sticker[0]))
            ->mapWithKeys(fn (array $sticker) => [(int) $sticker[0] => $sticker[1]]);

        foreach ($printed->keys()->chunk(self::MARK_CHUNK) as $ids) {
            $unchanged = $this->currentAttendees()
                ->with('localChurch')
                ->whereKey($ids)
                ->get()
                ->filter(fn (Attendee $attendee) => $this->fingerprint($attendee) === $printed[$attendee->id]);

            Attendee::whereKey($unchanged->modelKeys())->update(['sticker_printed_at' => now()]);
        }

        return redirect('/camp-ids');
    }

    /**
     * Changes whenever the text on the Attendee's sticker does.
     */
    private function fingerprint(Attendee $attendee): string
    {
        return hash('crc32b', json_encode([$attendee->first_name, $attendee->last_name, $attendee->localChurch->name]));
    }

    /**
     * @return Builder<Attendee>
     */
    private function currentAttendees(): Builder
    {
        return Attendee::whereHas('youthCamp', fn ($camp) => $camp->where('is_current', true));
    }
}
