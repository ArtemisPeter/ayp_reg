<?php

namespace Tests\Feature;

use App\Models\Attendee;
use App\Models\Circuit;
use App\Models\GateScan;
use App\Models\LocalChurch;
use App\Models\User;
use App\Models\YouthCamp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GateLogTest extends TestCase
{
    use RefreshDatabase;

    private YouthCamp $camp;

    private Circuit $digos;

    private Circuit $davao;

    private LocalChurch $grace;

    private LocalChurch $hope;

    private LocalChurch $zion;

    private User $security;

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-28 20:00', 'Asia/Manila'));
        $this->camp = YouthCamp::factory()->create(['year' => 2026, 'is_current' => true]);
        $this->digos = Circuit::factory()->create(['name' => 'Digos City']);
        $this->davao = Circuit::factory()->create(['name' => 'Davao City']);
        $this->grace = LocalChurch::factory()->create(['circuit_id' => $this->digos->id, 'name' => 'Grace Church']);
        $this->hope = LocalChurch::factory()->create(['circuit_id' => $this->digos->id, 'name' => 'Hope Church']);
        $this->zion = LocalChurch::factory()->create(['circuit_id' => $this->davao->id, 'name' => 'Zion Church']);
        $this->security = User::factory()->create(['role' => 'security', 'name' => 'Gate Guard One']);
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function scan(?Attendee $attendee, string $direction, string $at, array $overrides = []): GateScan
    {
        return GateScan::create($overrides + [
            'client_scan_id' => (string) Str::uuid(),
            'attendee_id' => $attendee?->id,
            'direction' => $direction,
            'scanned_by' => $this->security->id,
            'scanned_at' => CarbonImmutable::parse($at, 'Asia/Manila'),
            'is_mismatch' => false,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function statusesOn(string $url, ?User $user = null): array
    {
        return $this->actingAs($user ?? $this->secretary)
            ->get($url)
            ->assertOk()
            ->viewData('people')
            ->mapWithKeys(fn ($person) => [$person->first_name => $person->gate_status])
            ->all();
    }

    /**
     * Ana Inside (Grace), Ben Outside (Grace, Pastor), Carl Not Arrived (Hope), Dan Outside (Zion, Davao).
     */
    private function campInProgress(): void
    {
        $this->scan($this->attendeeIn($this->grace, 'Ana', 'Aquino'), 'in', '2026-12-28 08:00');
        $this->scan($this->attendeeIn($this->grace, 'Ben', 'Bautista', ['type' => 'pastor']), 'out', '2026-12-28 15:00');
        $this->attendeeIn($this->hope, 'Carl', 'Cruz');
        $this->scan($this->attendeeIn($this->zion, 'Dan', 'Dizon'), 'out', '2026-12-28 11:00');
    }

    public function test_each_attendees_gate_status_comes_from_their_most_recent_scan_that_was_not_removed(): void
    {
        $ana = $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $ben = $this->attendeeIn($this->grace, 'Ben', 'Bautista');
        $carl = $this->attendeeIn($this->grace, 'Carl', 'Cruz');
        $this->attendeeIn($this->grace, 'Dan', 'Dizon');

        $this->scan($ana, 'in', '2026-12-28 08:00');
        $this->scan($ana, 'out', '2026-12-28 13:00');
        $this->scan($ana, 'in', '2026-12-28 13:40');
        $this->scan($ben, 'in', '2026-12-28 08:00');
        $this->scan($ben, 'out', '2026-12-28 13:00');
        $this->scan($carl, 'in', '2026-12-28 08:00');
        $this->scan($carl, 'out', '2026-12-28 09:00')->delete();

        $this->assertSame(
            ['Ana' => 'inside', 'Ben' => 'outside', 'Carl' => 'inside', 'Dan' => 'not_arrived'],
            $this->statusesOn('/gate/log'),
        );
    }

    /**
     * @param  array<int, string>  $expected
     */
    #[DataProvider('statusChoices')]
    public function test_the_status_tab_choices_narrow_the_list_together(string $query, array $expected): void
    {
        $this->campInProgress();

        $url = strtr("/gate/log?{$query}", ['{digos}' => $this->digos->id, '{grace}' => $this->grace->id]);

        $this->assertSame($expected, array_keys($this->statusesOn($url)));
    }

    /**
     * @return array<string, array{string, array<int, string>}>
     */
    public static function statusChoices(): array
    {
        return [
            'nothing chosen, by Circuit then church then last name' => ['', ['Dan', 'Ana', 'Ben', 'Carl']],
            'empty form' => ['circuit=&church=&status=&type=&search=', ['Dan', 'Ana', 'Ben', 'Carl']],
            'circuit' => ['circuit={digos}', ['Ana', 'Ben', 'Carl']],
            'church' => ['church={grace}', ['Ana', 'Ben']],
            'status' => ['status=outside', ['Dan', 'Ben']],
            'not arrived' => ['status=not_arrived', ['Carl']],
            'type' => ['type=pastor', ['Ben']],
            'name search' => ['search=bau', ['Ben']],
            'several words must all match' => ['search=ana+aquino', ['Ana']],
            'together' => ['circuit={digos}&status=outside', ['Ben']],
            'longest since last scan first, not arrived last' => ['sort=since', ['Ana', 'Dan', 'Ben', 'Carl']],
            'unrecognised values are ignored' => ['status=asleep&type=x&sort=y&circuit=abc', ['Dan', 'Ana', 'Ben', 'Carl']],
        ];
    }

    public function test_the_counts_follow_the_other_choices_but_not_the_status_choice(): void
    {
        $this->campInProgress();

        $this->actingAs($this->secretary)
            ->get('/gate/log?status=outside')
            ->assertViewHas('counts', ['inside' => 1, 'outside' => 2, 'not_arrived' => 1]);

        $this->get("/gate/log?circuit={$this->digos->id}&status=inside")
            ->assertViewHas('counts', ['inside' => 1, 'outside' => 1, 'not_arrived' => 1]);
    }

    public function test_a_circuit_president_sees_only_their_own_circuit_whatever_they_choose(): void
    {
        $this->campInProgress();
        $president = User::factory()->create(['role' => 'circuit_president', 'circuit_id' => $this->digos->id]);

        $this->assertSame(['Ana', 'Ben', 'Carl'], array_keys($this->statusesOn('/gate/log', $president)));
        $this->assertSame(['Ana', 'Ben', 'Carl'], array_keys($this->statusesOn("/gate/log?circuit={$this->davao->id}", $president)));
        $this->assertSame([], array_keys($this->statusesOn("/gate/log?church={$this->zion->id}", $president)));
        $this->get('/gate/log')
            ->assertViewHas('counts', ['inside' => 1, 'outside' => 1, 'not_arrived' => 1])
            ->assertDontSee('Davao City');
    }

    public function test_a_circuit_president_without_a_circuit_sees_no_one(): void
    {
        $this->campInProgress();
        $president = User::factory()->create(['role' => 'circuit_president', 'circuit_id' => null]);

        $this->assertSame([], $this->statusesOn('/gate/log', $president));
    }

    public function test_past_camps_and_removed_attendees_are_not_listed(): void
    {
        $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $this->attendeeIn($this->grace, 'Old', 'Camper', ['youth_camp_id' => YouthCamp::factory()->create(['year' => 2025, 'is_current' => false])->id]);
        $this->attendeeIn($this->grace, 'Gone', 'Person')->delete();

        $this->assertSame(['Ana'], array_keys($this->statusesOn('/gate/log')));
    }

    /**
     * @return array<int, string>
     */
    private function historyOn(string $url, ?User $user = null): array
    {
        return $this->actingAs($user ?? $this->secretary)
            ->get($url)
            ->assertOk()
            ->viewData('scans')
            ->map(fn (GateScan $scan) => ($scan->attendee?->first_name ?? $scan->manual_name).' '.strtoupper($scan->direction->value).' '.$scan->scanned_at->format('H:i'))
            ->all();
    }

    /**
     * Yesterday and today at camp, with one scan removed in review and one typed by name.
     */
    private function twoDaysOfScans(): void
    {
        $ana = $this->attendeeIn($this->grace, 'Ana', 'Aquino');
        $ben = $this->attendeeIn($this->hope, 'Ben', 'Bautista');
        $dan = $this->attendeeIn($this->zion, 'Dan', 'Dizon');
        $nightGuard = User::factory()->create(['role' => 'security', 'name' => 'Night Guard']);

        $this->scan($ana, 'in', '2026-12-27 21:00');
        $this->scan($ana, 'out', '2026-12-28 07:30');
        $this->scan($ana, 'in', '2026-12-28 09:00', ['is_mismatch' => true, 'message' => 'Already IN since 7:30 AM.']);
        $this->scan($ben, 'in', '2026-12-28 08:15', ['scanned_by' => $nightGuard->id]);
        $this->scan($dan, 'out', '2026-12-28 10:00');
        $this->scan($dan, 'in', '2026-12-28 10:05')->delete();
        $this->scan(null, 'in', '2026-12-28 11:00', ['manual_name' => 'Late Comer', 'is_mismatch' => true]);
    }

    /**
     * @param  array<int, string>  $expected
     */
    #[DataProvider('historyChoices')]
    public function test_the_history_tab_shows_todays_scans_newest_first_narrowed_by_the_choices(string $query, array $expected): void
    {
        $this->twoDaysOfScans();

        $url = strtr("/gate/log?tab=history&{$query}", [
            '{digos}' => $this->digos->id,
            '{hope}' => $this->hope->id,
            '{night}' => User::where('name', 'Night Guard')->value('id'),
        ]);

        $this->assertSame($expected, $this->historyOn($url));
    }

    /**
     * @return array<string, array{string, array<int, string>}>
     */
    public static function historyChoices(): array
    {
        $today = ['Late Comer IN 11:00', 'Dan OUT 10:00', 'Ana IN 09:00', 'Ben IN 08:15', 'Ana OUT 07:30'];

        return [
            'today by default, removed scans left out' => ['', $today],
            'empty form' => ['circuit=&church=&search=&direction=&date=&scanned_by=&flagged=', $today],
            'another day' => ['date=2026-12-27', ['Ana IN 21:00']],
            'direction' => ['direction=out', ['Dan OUT 10:00', 'Ana OUT 07:30']],
            'scanned by' => ['scanned_by={night}', ['Ben IN 08:15']],
            'flagged only' => ['flagged=1', ['Late Comer IN 11:00', 'Ana IN 09:00']],
            'circuit leaves out typed names' => ['circuit={digos}', ['Ana IN 09:00', 'Ben IN 08:15', 'Ana OUT 07:30']],
            'church' => ['church={hope}', ['Ben IN 08:15']],
            'search finds typed names too' => ['search=late', ['Late Comer IN 11:00']],
            'search finds attendees' => ['search=aquino', ['Ana IN 09:00', 'Ana OUT 07:30']],
            'unrecognised values are ignored' => ['date=yesterday&direction=sideways&scanned_by=x', $today],
        ];
    }

    public function test_a_circuit_president_sees_only_their_own_circuits_scans_and_no_typed_names(): void
    {
        $this->twoDaysOfScans();
        $president = User::factory()->create(['role' => 'circuit_president', 'circuit_id' => $this->digos->id]);

        $this->assertSame(
            ['Ana IN 09:00', 'Ben IN 08:15', 'Ana OUT 07:30'],
            $this->historyOn("/gate/log?tab=history&circuit={$this->davao->id}", $president),
        );
    }

    public function test_scans_of_past_camp_attendees_are_not_in_the_history(): void
    {
        $old = $this->attendeeIn($this->grace, 'Old', 'Camper', ['youth_camp_id' => YouthCamp::factory()->create(['year' => 2025, 'is_current' => false])->id]);
        $this->scan($old, 'in', '2026-12-28 09:00');

        $this->assertSame([], $this->historyOn('/gate/log?tab=history'));
    }

    public function test_the_status_csv_holds_exactly_the_filtered_people(): void
    {
        $this->campInProgress();

        $csv = $this->actingAs($this->secretary)
            ->get("/gate/log/export/csv?circuit={$this->digos->id}&status=outside")
            ->assertOk()
            ->assertDownload('gate-status-2026-12-28.csv')
            ->streamedContent();

        $this->assertSame([
            ['Last Name', 'First Name', 'Local Church', 'Circuit', 'Type', 'Status', 'Last Scan'],
            ['Bautista', 'Ben', 'Grace Church', 'Digos City', 'Pastor', 'Outside', '2026-12-28 15:00'],
        ], array_map('str_getcsv', explode("\n", trim(substr($csv, 3)))));
    }

    public function test_the_history_csv_holds_exactly_the_filtered_scans(): void
    {
        $this->twoDaysOfScans();

        $csv = $this->actingAs($this->secretary)
            ->get('/gate/log/export/csv?tab=history&flagged=1')
            ->assertOk()
            ->assertDownload('gate-scans-2026-12-28.csv')
            ->streamedContent();

        $this->assertSame([
            ['Time', 'Direction', 'Last Name', 'First Name', 'Local Church', 'Circuit', 'Scanned By', 'Flagged', 'Note'],
            ['2026-12-28 11:00', 'IN', 'Late Comer', '', '', '', 'Gate Guard One', 'Yes', 'Entered by name'],
            ['2026-12-28 09:00', 'IN', 'Aquino', 'Ana', 'Grace Church', 'Digos City', 'Gate Guard One', 'Yes', 'Already IN since 7:30 AM.'],
        ], array_map('str_getcsv', explode("\n", trim(substr($csv, 3)))));
    }

    public function test_a_name_that_looks_like_a_spreadsheet_formula_is_exported_as_plain_text(): void
    {
        $this->attendeeIn($this->grace, '=HYPERLINK("x")', 'Cruz');

        $csv = $this->actingAs($this->secretary)->get('/gate/log/export/csv')->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_the_pdf_page_lists_the_filtered_rows_and_names_the_choices(): void
    {
        $this->campInProgress();

        $this->actingAs($this->secretary)
            ->get('/gate/log/export/pdf?status=outside')
            ->assertOk()
            ->assertSee('Status: Outside')
            ->assertSeeInOrder(['Dizon, Dan', 'Bautista, Ben'])
            ->assertDontSee('Aquino');

        $this->twoDaysOfScans();

        $this->get('/gate/log/export/pdf?tab=history&direction=out')
            ->assertOk()
            ->assertSee('December 28, 2026')
            ->assertSee('Direction: OUT')
            ->assertDontSee('Late Comer');
    }

    public function test_a_circuit_presidents_exports_never_include_other_circuits(): void
    {
        $this->campInProgress();
        $president = User::factory()->create(['role' => 'circuit_president', 'circuit_id' => $this->digos->id]);

        $this->actingAs($president);
        $this->assertStringNotContainsString('Dizon', $this->get("/gate/log/export/csv?circuit={$this->davao->id}")->streamedContent());
        $this->get("/gate/log/export/pdf?circuit={$this->davao->id}")->assertDontSee('Dizon')->assertSee('Aquino');
    }

    #[DataProvider('rolesWithAccess')]
    public function test_the_gate_log_is_open_to_staff_security_and_circuit_presidents(string $role, bool $allowed): void
    {
        $user = User::factory()->create(['role' => $role, 'circuit_id' => $role === 'circuit_president' ? $this->digos->id : null]);

        $this->actingAs($user);
        foreach (['/gate/log', '/gate/log?tab=history', '/gate/log/export/csv', '/gate/log/export/pdf'] as $url) {
            $this->get($url)->assertStatus($allowed ? 200 : 403);
        }
        $this->get('/dashboard')->{$allowed ? 'assertSee' : 'assertDontSee'}('href="/gate/log"', false);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function rolesWithAccess(): array
    {
        return [
            'admin' => ['admin', true],
            'secretary' => ['secretary', true],
            'security' => ['security', true],
            'circuit president' => ['circuit_president', true],
            'tabulator' => ['tabulator', false],
        ];
    }

    public function test_signed_out_visitors_are_sent_to_sign_in(): void
    {
        $this->get('/gate/log')->assertRedirect('/login');
        $this->get('/gate/log/export/csv')->assertRedirect('/login');
    }

    public function test_the_csv_starts_with_a_byte_order_mark_so_spreadsheets_read_accented_names(): void
    {
        $csv = $this->actingAs($this->secretary)->get('/gate/log/export/csv')->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
    }

    public function test_a_backslash_and_quote_in_a_name_cannot_split_off_a_formula_cell(): void
    {
        $this->attendeeIn($this->grace, 'Ana', 'X\\",=1+1,"');

        $csv = $this->actingAs($this->secretary)->get('/gate/log/export/csv')->streamedContent();
        $cells = array_merge(...array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(substr($csv, 3)))));

        $this->assertNotContains('=1+1', $cells);
        $this->assertContains('X\\",=1+1,"', $cells);
    }

    public function test_a_circuit_presidents_pdf_heading_never_names_another_circuits_church_or_other_accounts(): void
    {
        $president = User::factory()->create(['role' => 'circuit_president', 'circuit_id' => $this->digos->id]);

        $this->actingAs($president);
        $this->get("/gate/log/export/pdf?church={$this->zion->id}")->assertOk()->assertDontSee('Zion Church');
        $this->get("/gate/log/export/pdf?tab=history&scanned_by={$this->secretary->id}")->assertOk()->assertDontSee($this->secretary->name);
        $this->get("/gate/log/export/pdf?church={$this->hope->id}")->assertSee('Local Church: Hope Church');
    }

    #[DataProvider('arrayParameters')]
    public function test_list_values_in_the_address_are_ignored_rather_than_breaking_the_page(string $query): void
    {
        $this->actingAs($this->secretary);

        foreach (['/gate/log', '/gate/log/export/csv', '/gate/log/export/pdf'] as $url) {
            $this->get("{$url}?{$query}")->assertOk();
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function arrayParameters(): array
    {
        return [
            'search' => ['search[]=x'],
            'circuit' => ['circuit[]=1'],
            'church' => ['church[]=1'],
            'tab' => ['tab[]=history'],
            'date' => ['tab=history&date[]=x'],
            'scanned by' => ['tab=history&scanned_by[]=1'],
            'flagged' => ['tab=history&flagged[]=1'],
        ];
    }

    public function test_scans_of_a_removed_attendee_stay_in_history_marked_as_removed(): void
    {
        $gone = $this->attendeeIn($this->grace, 'Gone', 'Person');
        $this->scan($gone, 'in', '2026-12-28 08:00');
        $gone->delete();
        $president = User::factory()->create(['role' => 'circuit_president', 'circuit_id' => $this->davao->id]);

        $this->assertSame(['Gone IN 08:00'], $this->historyOn("/gate/log?tab=history&circuit={$this->digos->id}"));
        $this->get('/gate/log?tab=history')->assertSee('Removed attendee');
        $this->assertStringContainsString('Removed attendee', $this->get('/gate/log/export/csv?tab=history')->streamedContent());
        $this->get('/gate/log/export/pdf?tab=history')->assertSee('Person, Gone')->assertSee('Removed attendee');
        $this->assertSame([], $this->historyOn('/gate/log?tab=history', $president));
        $this->assertSame([], $this->statusesOn('/gate/log'));
    }

    public function test_the_pdf_heading_still_mentions_a_church_it_cannot_name(): void
    {
        $president = User::factory()->create(['role' => 'circuit_president', 'circuit_id' => $this->digos->id]);

        $this->actingAs($president)
            ->get("/gate/log/export/pdf?church={$this->zion->id}")
            ->assertSee('Local Church: not in your choices')
            ->assertDontSee('Everyone in the current camp');
    }
}
