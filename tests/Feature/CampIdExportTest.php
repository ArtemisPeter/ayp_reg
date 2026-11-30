<?php

namespace Tests\Feature;

use App\CampId\QrCodeSvg;
use App\Models\Attendee;
use App\Models\Circuit;
use App\Models\LocalChurch;
use App\Models\User;
use App\Models\YouthCamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CampIdExportTest extends TestCase
{
    use RefreshDatabase;

    private YouthCamp $camp;

    private Circuit $banga;

    private LocalChurch $lamba;

    protected function setUp(): void
    {
        parent::setUp();

        $this->camp = YouthCamp::factory()->create(['is_current' => true]);
        $this->banga = Circuit::factory()->create(['name' => 'Banga Circuit', 'colour' => '#1E90FF']);
        $this->lamba = LocalChurch::factory()->create(['circuit_id' => $this->banga->id, 'name' => 'Lamba Church']);

        $this->actingAs(User::factory()->create(['role' => 'secretary']));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function attendeeIn(LocalChurch $church, array $overrides = []): Attendee
    {
        return Attendee::factory()->create($overrides + ['youth_camp_id' => $this->camp->id, 'local_church_id' => $church->id]);
    }

    public function test_each_church_with_attendees_gets_one_pdf_inside_its_circuits_folder(): void
    {
        $digos = Circuit::factory()->create(['name' => 'Digos City']);
        $grace = LocalChurch::factory()->create(['circuit_id' => $digos->id, 'name' => 'Grace Church']);
        LocalChurch::factory()->create(['circuit_id' => $digos->id, 'name' => 'Empty Church']);
        $this->attendeeIn($grace);
        $this->attendeeIn($this->lamba);

        $this->getJson('/camp-ids/export')
            ->assertOk()
            ->assertJsonPath('churches.*.path', ['Banga Circuit/Lamba Church.pdf', 'Digos City/Grace Church.pdf'])
            ->assertJsonPath('churches.0.colour', '#1E90FF');
    }

    public function test_paths_are_safe_for_windows_and_never_overwrite_each_other(): void
    {
        $this->lamba->update(['name' => 'St. Peter/Paul: Main.']);
        $this->attendeeIn($this->lamba);
        $this->attendeeIn(LocalChurch::factory()->create(['circuit_id' => $this->banga->id, 'name' => 'St. Peter-Paul- main']));

        $paths = $this->getJson('/camp-ids/export')->json('churches.*.path');

        $this->assertEqualsCanonicalizing(
            ['banga circuit/st. peter-paul- main.pdf', 'banga circuit/st. peter-paul- main (2).pdf'],
            array_map(mb_strtolower(...), $paths),
        );
    }

    public function test_a_churchs_cards_include_printed_ones_and_nothing_is_marked_as_printed(): void
    {
        $this->app->instance(QrCodeSvg::class, new class implements QrCodeSvg
        {
            public function render(string $payload): string
            {
                return "qr:{$payload}";
            }
        });
        $printed = $this->attendeeIn($this->lamba, ['first_name' => 'Ana', 'last_name' => 'Aquino', 'printed_at' => now()]);
        $waiting = $this->attendeeIn($this->lamba, ['first_name' => 'Ben', 'last_name' => 'Bautista']);
        $reprint = $this->attendeeIn($this->lamba, ['first_name' => 'Carl', 'last_name' => 'Cruz', 'printed_at' => now(), 'needs_reprint' => true]);
        $this->attendeeIn($this->lamba, ['youth_camp_id' => YouthCamp::factory()->create(['year' => 2025, 'is_current' => false])->id]);
        $this->attendeeIn(LocalChurch::factory()->create(['circuit_id' => $this->banga->id]));

        $this->getJson('/camp-ids/export')->assertOk();
        $this->getJson("/camp-ids/export/{$this->lamba->id}")
            ->assertOk()
            ->assertExactJson(['cards' => [
                ['first_name' => 'Ana', 'qr' => "qr:{$printed->qr_code}"],
                ['first_name' => 'Ben', 'qr' => "qr:{$waiting->qr_code}"],
                ['first_name' => 'Carl', 'qr' => "qr:{$reprint->qr_code}"],
            ]]);

        $this->assertNotNull($printed->fresh()->printed_at);
        $this->assertNull($waiting->fresh()->printed_at);
        $this->assertTrue($reprint->fresh()->needs_reprint);
    }

    #[DataProvider('rolesThatCannotPrint')]
    public function test_other_roles_cannot_download_camp_ids(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role, 'circuit_id' => $role === 'circuit_president' ? $this->banga->id : null]));

        $this->getJson('/camp-ids/export')->assertForbidden();
        $this->getJson("/camp-ids/export/{$this->lamba->id}")->assertForbidden();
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
}
