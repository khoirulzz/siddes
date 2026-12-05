<?php

namespace Tests\Feature;

use App\Models\PbbPaymentRequest;
use App\Models\PbbTaxObject;
use App\Models\User;
use App\Services\PbbImportService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PbbNopLookupTest extends TestCase
{
    use RefreshDatabase;

    private const NOP = '00.12.345.678.901-2345.6';

    private const DIGITS = '001234567890123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['visitor_statistics.enabled' => false]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_web_and_mobile_lookup_accept_formatting_and_preserve_leading_zeroes(): void
    {
        $this->taxObject();
        foreach ([route('services.api.search-nop'), '/api/v1/search-nop'] as $url) {
            foreach ([self::NOP, self::DIGITS, "(00)12/345-678.901\t2345 6"] as $nop) {
                $this->getJson($url.'?'.http_build_query(['nop' => $nop]))->assertOk()
                    ->assertJsonPath('success', true)->assertJsonPath('nop', self::NOP)
                    ->assertJsonPath('tax_year', 2026)->assertJsonPath('amount_due', 200.25);
            }
        }
        Http::assertNothingSent();
    }

    public function test_mobile_submission_selects_requested_or_latest_year_and_deduplicates_aliases(): void
    {
        $this->taxObject(['tax_year' => 2025, 'amount_due' => '100.10']);
        $this->taxObject();

        foreach ([2025, null] as $year) {
            $nops = [['nop' => self::DIGITS, 'tax_year' => $year], ['nop' => self::NOP, 'tax_year' => $year]];
            $response = $this->postJson('/api/v1/pbb', $this->submission($nops))->assertOk()->assertJsonPath('success', true);
            $saved = PbbPaymentRequest::where('ticket_code', $response->json('ticket_code'))->firstOrFail();
            $this->assertSame(self::NOP, $saved->nop);
            $this->assertCount(1, $saved->requested_nops);
            $this->assertSame($year ?? 2026, $saved->requested_nops[0]['tax_year']);
            $this->assertSame(self::NOP, $saved->requested_nops[0]['nop']);
            $this->assertSame($year === 2025 ? '100.10' : '200.25', $saved->amount_due);
        }
        Http::assertNothingSent();
    }

    public function test_legacy_null_and_empty_normalization_are_read_without_mutating_rows(): void
    {
        foreach ([null, ''] as $normalized) {
            $object = $this->taxObject(['nop_normalized' => $normalized]);
            foreach ([route('services.api.search-nop'), '/api/v1/search-nop'] as $url) {
                $this->getJson($url.'?nop='.self::DIGITS)->assertOk()->assertJsonPath('nop', self::NOP);
            }
            $this->assertSame($normalized, $object->fresh()->nop_normalized);
            $this->assertSame('2026-01-02 00:00:00', $object->fresh()->getRawOriginal('updated_at'));
            DB::table('pbb_tax_objects')->where('id', $object->id)->delete();
        }
    }

    public function test_newer_legacy_year_is_not_hidden_by_an_older_indexed_match(): void
    {
        $older = $this->taxObject(['tax_year' => 2025, 'amount_due' => '100.10']);
        $latest = $this->taxObject(['nop' => "00/12-345.678.901\t2345 6", 'nop_normalized' => null]);

        foreach ([route('services.api.search-nop'), '/api/v1/search-nop'] as $url) {
            $this->getJson($url.'?nop='.self::DIGITS)->assertOk()
                ->assertJsonPath('nop', $latest->nop)->assertJsonPath('tax_year', 2026);
            $this->getJson($url.'?nop='.self::DIGITS.'&tax_year=2025')->assertOk()
                ->assertJsonPath('nop', self::NOP)->assertJsonPath('tax_year', 2025);
        }
        $response = $this->postJson('/api/v1/pbb', $this->submission([['nop' => self::DIGITS]]))->assertOk();
        $this->assertSame($latest->nop, PbbPaymentRequest::where('ticket_code', $response->json('ticket_code'))->firstOrFail()->nop);
        $this->assertNull($latest->fresh()->nop_normalized);

        DB::table('pbb_tax_objects')->where('id', $older->id)->update(['nop_normalized' => null]);
        DB::table('pbb_tax_objects')->where('id', $latest->id)->update(['nop_normalized' => self::DIGITS]);
        $this->getJson('/api/v1/search-nop?nop='.self::DIGITS)->assertOk()->assertJsonPath('tax_year', 2026);
        $this->getJson('/api/v1/search-nop?nop='.self::DIGITS.'&tax_year=2025')->assertOk()->assertJsonPath('tax_year', 2025);
        $this->getJson('/api/v1/search-nop?nop='.self::DIGITS.'&tax_year=2024')->assertNotFound();
    }

    public function test_legacy_lookup_continues_beyond_the_first_batch(): void
    {
        $rows = [];
        for ($index = 0; $index < 201; $index++) {
            $rows[] = $this->row(['nop' => '99'.str_pad((string) $index, 16, '0', STR_PAD_LEFT), 'nop_normalized' => null]);
        }
        DB::table('pbb_tax_objects')->insert($rows);
        $this->taxObject(['tax_year' => 2025, 'nop_normalized' => null]);

        $this->getJson('/api/v1/search-nop?nop='.self::DIGITS)->assertOk()->assertJsonPath('tax_year', 2025);
        $this->assertDatabaseCount('pbb_tax_objects', 202);
        $this->assertSame(202, DB::table('pbb_tax_objects')->whereNull('nop_normalized')->count());
    }

    public function test_admin_create_and_update_save_the_normalized_identifier(): void
    {
        $payload = [
            'nop' => self::NOP, 'tax_year' => 2026, 'nama_wp_sppt' => 'Wajib Pajak Sintetis',
            'jalan_wp_sppt' => 'Alamat pengujian', 'desa_wp_sppt' => 'Desa pengujian',
            'jalan_op_sppt' => 'Objek pengujian', 'pbb_terhutang' => '12.34',
            'nop_normalized' => 'untrusted-input',
        ];
        $this->post(route('dashboard.pbb-tax-objects.store'), $payload)->assertRedirect(route('login'));
        $user = new User(['name' => 'Synthetic PBB Operator', 'email' => 'pbb@example.test', 'role' => 'operator']);
        $user->id = 42;
        $this->actingAs($user)->post(route('dashboard.pbb-tax-objects.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard.pbb-tax-objects.index'));
        $object = PbbTaxObject::firstOrFail();
        $this->assertSame(self::DIGITS, $object->nop_normalized);
        $this->assertSame('12.34', $object->amount_due);

        $payload['nop'] = '00/98-765.432.109 8765.4';
        $this->put(route('dashboard.pbb-tax-objects.update', $object->id), $payload)
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard.pbb-tax-objects.index'));
        $this->assertSame('009876543210987654', $object->fresh()->nop_normalized);
        $this->getJson('/api/v1/search-nop?nop=009876543210987654')->assertOk()->assertJsonPath('nop', $payload['nop']);
        $this->getJson('/api/v1/search-nop?nop='.self::DIGITS)->assertNotFound();
    }

    public function test_model_writes_recompute_derived_normalization_including_single_zero(): void
    {
        $object = PbbTaxObject::create($this->row(['nop_normalized' => 'incorrect']));
        $this->assertSame(self::DIGITS, $object->fresh()->nop_normalized);
        $object->update(['nop' => '00/98-765.432.109 8765.4', 'nop_normalized' => 'outdated']);
        $this->assertSame('009876543210987654', $object->fresh()->nop_normalized);
        $object->update(['nop_normalized' => 'incorrect']);
        $this->assertSame('009876543210987654', $object->fresh()->nop_normalized);
        PbbTaxObject::select(['id', 'notes'])->findOrFail($object->id)->update(['notes' => 'Synthetic partial update']);
        $this->assertSame('009876543210987654', $object->fresh()->nop_normalized);
        $object->update(['nop' => '0']);
        $this->assertSame('0', $object->fresh()->nop_normalized);
    }

    public function test_unknown_partial_and_non_digit_inputs_do_not_match_other_objects(): void
    {
        $this->taxObject();
        $this->taxObject(['nop' => '99/99', 'nop_normalized' => '']);
        foreach (['1234567890123456', '001234', 'unknown', '%_', "' OR 1=1 --"] as $nop) {
            $this->getJson('/api/v1/search-nop?'.http_build_query(['nop' => $nop]))->assertNotFound();
        }
        $this->postJson('/api/v1/pbb', $this->submission([['nop' => 'unknown']]))->assertUnprocessable();
        $this->assertDatabaseCount('pbb_payment_requests', 0);
    }

    public function test_lookup_and_submission_keep_input_validation(): void
    {
        foreach ([[], ['nop' => ' '], ['nop' => str_repeat('1', 41)], ['nop' => self::DIGITS, 'tax_year' => 'invalid']] as $query) {
            $this->getJson('/api/v1/search-nop?'.http_build_query($query))->assertUnprocessable();
        }
        $this->postJson('/api/v1/pbb', $this->submission([['nop' => 1234567890]]))->assertUnprocessable();
        $this->postJson('/api/v1/pbb', $this->submission([['nop' => self::DIGITS, 'tax_year' => 1999]]))->assertUnprocessable();
        $this->assertDatabaseCount('pbb_payment_requests', 0);
    }

    public function test_imported_identifiers_follow_the_same_normalization_rule(): void
    {
        $nop = "(00)12/345-678.901\t2345 6";
        $file = UploadedFile::fake()->createWithContent('synthetic-pbb.csv',
            "nop;tax_year;nama_wp_sppt;jalan_wp_sppt;desa_wp_sppt;jalan_op_sppt;pbb_terhutang\n".
            $nop.";2026;Wajib Pajak Sintetis;Alamat pengujian;Desa pengujian;Objek pengujian;12.34\n");
        $import = app(PbbImportService::class);
        $preview = $import->preview($file, null);
        $this->assertSame(1, $preview['summary']['valid']);
        $this->assertSame(self::DIGITS, $preview['rows'][0]['tax_object_data']['nop_normalized']);
        $result = $import->commit($preview, 'synthetic-pbb.csv');
        $this->assertSame(1, $result['inserted']);
        $this->assertSame(self::DIGITS, PbbTaxObject::firstOrFail()->nop_normalized);
        $this->getJson('/api/v1/search-nop?nop='.self::DIGITS)->assertOk()->assertJsonPath('amount_due', 12.34);
        Http::assertNothingSent();
    }

    public function test_stale_normalization_never_returns_a_different_raw_identifier(): void
    {
        $otherNop = '00/98-765.432.109 8765.4';
        $this->taxObject(['nop' => $otherNop]); // Stale derived value points at another NOP.
        foreach ([route('services.api.search-nop'), '/api/v1/search-nop'] as $url) {
            $this->getJson($url.'?nop='.self::DIGITS)->assertNotFound();
        }
        $this->postJson('/api/v1/pbb', $this->submission([['nop' => self::DIGITS]]))->assertUnprocessable();
        $this->assertDatabaseCount('pbb_payment_requests', 0);

        $this->repairMigration()->up();
        $this->getJson('/api/v1/search-nop?nop=009876543210987654')->assertOk()->assertJsonPath('nop', $otherNop);
    }

    public function test_forward_repair_only_corrects_derived_values_and_is_repeatable(): void
    {
        $expected = [];
        foreach ([
            [['tax_year' => 2025, 'nop_normalized' => null], self::DIGITS],
            [['nop_normalized' => ''], self::DIGITS],
            [['nop' => "(00)12/345-678.901\t2345 6", 'nop_normalized' => "(00)12345678901\t23456"], self::DIGITS],
            [['nop' => '00/98-765.432.109 8765.4'], '009876543210987654'],
            [['nop' => '0', 'nop_normalized' => ''], '0'],
        ] as [$overrides, $normalized]) {
            $object = $this->taxObject($overrides);
            $expected[$object->id] = $normalized;
        }
        $readRows = fn () => DB::table('pbb_tax_objects')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $before = $readRows();
        $wanted = array_map(fn ($row) => array_replace($row, ['nop_normalized' => $expected[$row['id']]]), $before);
        $migration = $this->repairMigration();
        $migration->up();
        $this->assertSame($wanted, $readRows());
        $migration->up();
        $this->assertSame($wanted, $readRows());
        $migration->down();
        $this->assertSame($wanted, $readRows());
        $this->assertDatabaseHas('migrations', ['migration' => '2026_12_04_000001_repair_pbb_nop_normalization']);
    }

    private function repairMigration(): Migration
    {
        return require database_path('migrations/2026_12_04_000001_repair_pbb_nop_normalization.php');
    }

    private function submission(array $nops): array
    {
        return ['applicant_name' => 'Pemohon Sintetis', 'phone' => '080000000000', 'nops' => $nops];
    }

    private function taxObject(array $overrides = []): PbbTaxObject
    {
        // Query builder intentionally reproduces legacy rows without model events.
        $id = DB::table('pbb_tax_objects')->insertGetId($this->row($overrides));

        return PbbTaxObject::findOrFail($id);
    }

    private function row(array $overrides = []): array
    {
        return array_replace([
            'nop' => self::NOP, 'nop_normalized' => self::DIGITS, 'tax_year' => 2026,
            'tax_name' => 'Wajib Pajak Sintetis', 'tax_address' => 'Alamat pengujian',
            'amount_due' => '200.25', 'status' => 'Belum Lunas',
            'created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00',
        ], $overrides);
    }
}
