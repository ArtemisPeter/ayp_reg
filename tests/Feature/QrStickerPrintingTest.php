<?php

namespace Tests\Feature;

use App\CampId\QrCodeSvg;
use App\Models\Attendee;
use App\Models\Circuit;
use App\Models\LocalChurch;
use App\Models\User;
use App\Models\YouthCamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QrStickerPrintingTest extends TestCase
{
    use RefreshDatabase;

    private YouthCamp $camp;

    private LocalChurch $grace;

    private LocalChurch $hope;

    private LocalChurch $zion;

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->camp = YouthCamp::factory()->create(['year' => 2026, 'is_current' => true]);
        $digos = Circuit::factory()->create(['name' => 'Digos City']);
        $davao = Circuit::factory()->create(['name' => 'Davao City']);
        $this->grace = LocalChurch::factory()->create(['circuit_id' => $digos->id, 'name' => 'Grace Church']);
        $this->hope = LocalChurch::factory()->create(['circuit_id' => $digos->id, 'name' => 'Hope Church']);
        $this->zion = LocalChurch::factory()->create(['circuit_id' => $davao->id, 'name' => 'Zion Church']);
        $this->secretary = User::factory()->create(['role' => 'secretary']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function attendeeIn(LocalChurch $church, string $first, string $last, array $overrides = []): Attendee
    {
        return Attendee::factory()->create($overrides + [
            'youth_camp_id' => $this->camp->id,
            'local_church_id' => $church->id,
            'first_name' => $first,
            'last_name' => $last,
        ]);
    }

    public function test_the_stickers_show_full_name_and_local_church_ordered_by_circuit_church_and_last_name(): void
    {
        $this->attendeeIn($this->hope, 'Carl', 'Abad');
        $this->attendeeIn($this->grace, 'Ben', 'Zamora');
        $this->attendeeIn($this->grace, 'Ana', 'Bautista', ['registration_type' => 'on_site']);
        $this->attendeeIn($this->zion, 'Dan', 'Yap');

        $this->actingAs($this->secretary)
            ->get('/qr-stickers')
            ->assertOk()
            ->assertSeeInOrder([
                'Dan Yap', 'Zion Church',
                'Ana Bautista', 'Grace Church',
                'Ben Zamora', 'Grace Church',
                'Carl Abad', 'Hope Church',
            ]);
    }

    /**
     * @param  array<int, string>  $expected
     */
    #[DataProvider('choices')]
    public function test_the_optional_choices_narrow_the_stickers_together(string $query, array $expected): void
    {
        $this->attendeeIn($this->grace, 'GracePre', 'A');
        $this->attendeeIn($this->grace, 'GraceSite', 'B', ['registration_type' => 'on_site']);
        $this->attendeeIn($this->hope, 'HopeSite', 'C', ['registration_type' => 'on_site']);
        $this->attendeeIn($this->zion, 'ZionPre', 'D');

        $url = strtr("/qr-stickers?{$query}", [
            '{digos}' => $this->grace->circuit_id,
            '{davao}' => $this->zion->circuit_id,
            '{grace}' => $this->grace->id,
        ]);

        $this->actingAs($this->secretary)
            ->get($url)
            ->assertOk()
            ->assertViewHas('attendees', fn ($attendees) => $attendees->pluck('first_name')->all() === $expected);
    }

    /**
     * @return array<string, array{string, array<int, string>}>
     */
    public static function choices(): array
    {
        return [
            'nothing chosen' => ['', ['ZionPre', 'GracePre', 'GraceSite', 'HopeSite']],
            'nothing chosen in the form' => ['circuit=&church=&registration=', ['ZionPre', 'GracePre', 'GraceSite', 'HopeSite']],
            'circuit' => ['circuit={digos}', ['GracePre', 'GraceSite', 'HopeSite']],
            'church' => ['church={grace}', ['GracePre', 'GraceSite']],
            'registration type' => ['registration=on_site', ['GraceSite', 'HopeSite']],
            'all three' => ['circuit={digos}&church={grace}&registration=on_site', ['GraceSite']],
            'church outside the circuit' => ['circuit={davao}&church={grace}', []],
        ];
    }

    public function test_an_unrecognised_choice_is_refused_instead_of_printing_everyone(): void
    {
        $this->actingAs($this->secretary)
            ->get('/qr-stickers?circuit=abc&church=999999&registration=walkin&status=maybe')
            ->assertSessionHasErrors(['circuit', 'church', 'registration', 'status']);
    }

    public function test_past_camps_and_deleted_attendees_get_no_sticker(): void
    {
        $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $this->attendeeIn($this->grace, 'Old', 'Camper', ['youth_camp_id' => YouthCamp::factory()->create(['year' => 2025, 'is_current' => false])->id]);
        $this->attendeeIn($this->grace, 'Gone', 'Person')->delete();

        $this->actingAs($this->secretary)
            ->get('/qr-stickers?status=all')
            ->assertSee('Ana Aquino')
            ->assertDontSee('Old Camper')
            ->assertDontSee('Gone Person');
    }

    /**
     * What the sticker page would send for the stickers it shows.
     */
    private function stickersOn(string $url): string
    {
        return $this->actingAs($this->secretary)->get($url)->assertOk()->viewData('stickers');
    }

    public function test_only_stickers_on_the_marked_print_leave_the_not_yet_printed_list(): void
    {
        $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $this->attendeeIn($this->hope, 'Ben', 'Bautista');

        $this->actingAs($this->secretary)
            ->post('/qr-stickers/printed', ['stickers' => $this->stickersOn("/qr-stickers?church={$this->grace->id}")])
            ->assertRedirect('/camp-ids');

        $this->get('/qr-stickers')->assertDontSee('Ana Aquino')->assertSee('Ben Bautista');
        $this->get('/qr-stickers?status=pending')->assertDontSee('Ana Aquino')->assertSee('Ben Bautista');
        $this->get('/qr-stickers?status=all')->assertSee('Ana Aquino')->assertSee('Ben Bautista');
    }

    public function test_viewing_the_stickers_marks_nothing(): void
    {
        $this->attendeeIn($this->grace, 'Ana', 'Aquino');

        $this->stickersOn('/qr-stickers');

        $this->get('/qr-stickers')->assertSee('Ana Aquino');
    }

    public function test_sticker_marks_and_camp_id_marks_do_not_affect_each_other(): void
    {
        $ana = $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $ben = $this->attendeeIn($this->grace, 'Ben', 'Bautista');
        $circuitId = $this->grace->circuit_id;

        $this->actingAs($this->secretary)->post("/camp-ids/{$circuitId}/printed", ['attendee_ids' => [$ana->id]]);
        $this->get('/qr-stickers')->assertSee('Ana Aquino');

        $this->post('/qr-stickers/printed', ['stickers' => $this->stickersOn('/qr-stickers')]);
        $this->get("/camp-ids/{$circuitId}/fronts")->assertSee('Ben')->assertDontSee('Ana');
        $this->assertNull($ben->fresh()->printed_at);
    }

    /**
     * @param  array<string, string>  $change
     */
    #[DataProvider('corrections')]
    public function test_correcting_what_the_sticker_shows_puts_it_back_to_not_yet_printed(array $change, bool $needsNewSticker): void
    {
        $ana = $this->attendeeIn($this->grace, 'Ana', 'Aquino', ['birthday' => '2005-01-31', 'is_baptized' => false]);
        $this->actingAs($this->secretary)->post('/qr-stickers/printed', ['stickers' => $this->stickersOn('/qr-stickers')]);

        if (isset($change['local_church_id'])) {
            $change['local_church_id'] = $this->hope->id;
        }

        $this->put("/attendees/{$ana->id}", $change + [
            'first_name' => 'Ana',
            'middle_name' => '',
            'last_name' => 'Aquino',
            'local_church_id' => $this->grace->id,
            'birthday' => '2005-01-31',
            'baptismal' => 'No',
            'type' => 'Y',
        ])->assertRedirect('/attendees');

        $this->get('/qr-stickers')->assertViewHas('attendees', fn ($attendees) => $attendees->count() === ($needsNewSticker ? 1 : 0));
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function corrections(): array
    {
        return [
            'first name' => [['first_name' => 'Anna'], true],
            'last name' => [['last_name' => 'Akino'], true],
            'local church' => [['local_church_id' => 'hope'], true],
            'details not on the sticker' => [['middle_name' => 'Lopez', 'birthday' => '2004-02-01', 'baptismal' => 'Yes'], false],
            'nothing' => [[], false],
        ];
    }

    public function test_a_name_corrected_while_the_print_was_open_is_not_marked_as_printed(): void
    {
        $ana = $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $this->attendeeIn($this->grace, 'Ben', 'Bautista');
        $stickers = $this->stickersOn('/qr-stickers');

        $ana->update(['last_name' => 'Akino']);

        $this->post('/qr-stickers/printed', ['stickers' => $stickers]);

        $this->get('/qr-stickers')->assertSee('Ana Akino')->assertDontSee('Ben Bautista');
    }

    public function test_more_stickers_than_php_allows_form_fields_are_all_marked(): void
    {
        $now = now();
        Attendee::insert(array_map(fn (int $number) => [
            'youth_camp_id' => $this->camp->id,
            'local_church_id' => $this->grace->id,
            'first_name' => "Camper {$number}",
            'last_name' => 'Cruz',
            'birthday' => '2005-01-31',
            'is_baptized' => false,
            'type' => 'youth',
            'registration_type' => 'pre_registration',
            'qr_code' => (string) Str::ulid(),
            'created_at' => $now,
            'updated_at' => $now,
        ], range(1, 1100)));

        $this->actingAs($this->secretary)->post('/qr-stickers/printed', ['stickers' => $this->stickersOn('/qr-stickers')]);

        $this->get('/qr-stickers')->assertViewHas('attendees', fn ($attendees) => $attendees->isEmpty());
    }

    public function test_past_camp_attendees_cannot_be_marked(): void
    {
        $old = $this->attendeeIn($this->grace, 'Old', 'Camper');
        $stickers = $this->stickersOn('/qr-stickers');
        $old->update(['youth_camp_id' => YouthCamp::factory()->create(['year' => 2025, 'is_current' => false])->id]);

        $this->post('/qr-stickers/printed', ['stickers' => $stickers])->assertRedirect('/camp-ids');

        $this->assertNull($old->fresh()->sticker_printed_at);
    }

    public function test_marking_needs_a_well_formed_list(): void
    {
        $this->actingAs($this->secretary)->post('/qr-stickers/printed', [])->assertSessionHasErrors('stickers');
        $this->post('/qr-stickers/printed', ['stickers' => ['1']])->assertSessionHasErrors('stickers');
        $this->post('/qr-stickers/printed', ['stickers' => 'abc,,1:,:x'])->assertRedirect('/camp-ids');
    }

    public function test_the_page_loads_each_attendees_qr_code_by_id_without_marking_anything(): void
    {
        $this->app->instance(QrCodeSvg::class, new class implements QrCodeSvg
        {
            public function render(string $payload): string
            {
                return "<svg>{$payload}</svg>";
            }
        });
        $ana = $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $ben = $this->attendeeIn($this->hope, 'Ben', 'Bautista');
        $this->attendeeIn($this->hope, 'Carl', 'Cruz');
        $old = $this->attendeeIn($this->grace, 'Old', 'Camper', ['youth_camp_id' => YouthCamp::factory()->create(['year' => 2025, 'is_current' => false])->id]);

        $this->actingAs($this->secretary)
            ->getJson("/qr-stickers/codes?ids={$ana->id},{$ben->id},{$old->id}")
            ->assertOk()
            ->assertExactJson(['codes' => [
                $ana->id => "<svg>{$ana->qr_code}</svg>",
                $ben->id => "<svg>{$ben->qr_code}</svg>",
            ]]);

        $this->get('/qr-stickers')->assertSee('Ana Aquino')->assertSee('Ben Bautista');
    }

    public function test_one_request_cannot_ask_for_too_many_qr_codes(): void
    {
        $this->actingAs($this->secretary)
            ->getJson('/qr-stickers/codes?ids='.implode(',', range(1, 101)))
            ->assertUnprocessable();
        $this->getJson('/qr-stickers/codes?ids=1,x')->assertUnprocessable();
    }

    #[DataProvider('rolesThatCannotPrint')]
    public function test_only_the_secretary_and_admin_can_print_stickers(string $role): void
    {
        $ana = $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $user = User::factory()->create(['role' => $role, 'circuit_id' => $role === 'circuit_president' ? $this->grace->circuit_id : null]);

        $this->actingAs($user)->get('/qr-stickers')->assertForbidden();
        $this->get("/qr-stickers/codes?ids={$ana->id}")->assertForbidden();
        $this->post('/qr-stickers/printed', ['stickers' => "{$ana->id}:x"])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']))->get('/qr-stickers')->assertOk();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesThatCannotPrint(): array
    {
        return [
            'circuit president' => ['circuit_president'],
            'security' => ['security'],
            'tabulator' => ['tabulator'],
        ];
    }

    public function test_the_camp_ids_page_offers_every_circuit_and_church_even_when_no_camp_id_is_waiting(): void
    {
        $this->attendeeIn($this->grace, 'Ana', 'Aquino', ['printed_at' => now()]);

        $this->actingAs($this->secretary)
            ->get('/camp-ids')
            ->assertOk()
            ->assertSee('action="/qr-stickers"', false)
            ->assertSeeInOrder(['Davao City', 'Digos City', 'Grace Church', 'Hope Church', 'On-Site', 'Only not yet printed']);
    }
}
