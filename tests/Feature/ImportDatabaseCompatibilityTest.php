<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\PbbTaxObject;
use App\Models\PopulationRecord;
use App\Models\User;
use App\Services\PbbImportService;
use App\Services\PopulationHouseholdSyncService;
use App\Services\PopulationImportService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ImportDatabaseCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['visitor_statistics.enabled' => false]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_pbb_reimport_keeps_decimal_values_and_reports_unchanged(): void
    {
        $service = app(PbbImportService::class);
        $file = $this->pbbFile(['pbb_terhutang' => '12,30', 'luas_tanah_sppt' => '10,50']);
        $preview = $service->preview($file, null);
        $this->assertSame(1, $preview['summary']['valid']);
        $this->assertSame(1, $service->commit($preview, 'synthetic-pbb.csv')['inserted']);
        $object = PbbTaxObject::query()->firstOrFail();
        $this->assertSame('12.30', $object->pbb_terhutang);
        $this->assertSame('12.30', $object->amount_due);
        $this->assertSame('10.50', $object->land_area);

        $again = $service->preview($this->pbbFile(['pbb_terhutang' => '12,30', 'luas_tanah_sppt' => '10,50']), null);
        $this->assertSame(1, $again['summary']['unchanged']);
        $this->assertSame(1, $service->commit($again, 'synthetic-pbb.csv')['unchanged']);
        $this->assertDatabaseCount('pbb_tax_objects', 1);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidPbbDatabaseValues')]
    public function test_pbb_preview_rejects_values_that_do_not_fit_mapped_columns(array $overrides): void
    {
        $preview = app(PbbImportService::class)->preview($this->pbbFile($overrides), null);
        $this->assertSame(1, $preview['summary']['invalid']);
        $this->assertSame(0, $preview['summary']['valid']);
        $this->assertDatabaseCount('pbb_tax_objects', 0);
    }

    public static function invalidPbbDatabaseValues(): array
    {
        return [
            'raw nop exceeds varchar 255' => [['nop' => str_repeat('1', 256)]],
            'normalized nop exceeds varchar 40' => [['nop' => str_repeat('1', 41)]],
            'legacy amount exceeds decimal 12 2' => [['pbb_terhutang' => '10000000000.00']],
            'legacy land exceeds decimal 12 2' => [['luas_tanah_sppt' => '10000000000.00']],
            'legacy building exceeds decimal 12 2' => [['luas_bangunan_sppt' => '10000000000.00']],
            'nonfinite amount' => [['pbb_terhutang' => str_repeat('9', 400)]],
            'amount requires rounding' => [['pbb_terhutang' => '12.345']],
            'land requires rounding' => [['luas_tanah_sppt' => '10.125']],
            'negative area' => [['luas_bangunan_sppt' => '-0.01']],
            'scientific notation overflow' => [['pbb_terhutang' => '1e309']],
            'scientific notation amount' => [['pbb_terhutang' => '1e3']],
            'letters embedded in digits' => [['pbb_terhutang' => '12abc34']],
        ];
    }

    #[DataProvider('validCurrencyFormatting')]
    public function test_pbb_currency_and_whitespace_formatting_remains_supported(string $amount): void
    {
        $service = app(PbbImportService::class);
        $preview = $service->preview($this->pbbFile(['pbb_terhutang' => $amount]), null);
        $this->assertSame(1, $preview['summary']['valid']);
        $this->assertSame(1, $service->commit($preview, 'synthetic-pbb.csv')['inserted']);
        $this->assertSame('1234.50', PbbTaxObject::query()->firstOrFail()->amount_due);
    }

    public static function validCurrencyFormatting(): array
    {
        return [
            'rupiah prefix and Indonesian separators' => ['Rp. 1.234,50'],
            'IDR prefix and English separators' => ['IDR 1,234.50'],
            'whitespace grouping' => [' 1 234,50 '],
        ];
    }

    public function test_pbb_exact_decimal_boundaries_and_trailing_zero_precision_remain_valid(): void
    {
        $service = app(PbbImportService::class);
        $values = [
            'pbb_terhutang' => '9999999999.990',
            'luas_tanah_sppt' => '9999999999.99',
            'luas_bangunan_sppt' => '0.000',
        ];
        $preview = $service->preview($this->pbbFile($values), null);
        $this->assertSame(1, $preview['summary']['valid']);
        $this->assertSame(1, $service->commit($preview, 'synthetic-pbb.csv')['inserted']);
        $object = PbbTaxObject::query()->firstOrFail();
        $this->assertSame('9999999999.99', $object->amount_due);
        $this->assertSame('9999999999.99', $object->land_area);
        $this->assertSame('0.00', $object->building_area);
        $again = $service->preview($this->pbbFile($values), null);
        $this->assertSame(1, $again['summary']['unchanged']);
    }

    public function test_pbb_commit_rejects_same_filename_with_different_contents(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $preview = $this->actingAs($user)->postJson(route('dashboard.pbb-tax-objects.import.preview'), [
            'file' => $this->pbbFile(),
        ])->assertOk();

        $this->actingAs($user)->postJson(route('dashboard.pbb-tax-objects.import.commit'), [
            'file' => $this->pbbFile(['nama_wp_sppt' => 'File Pengganti Sintetis']),
            'preview_token' => $preview->json('token'),
        ])->assertUnprocessable();
        $this->assertDatabaseCount('pbb_tax_objects', 0);
    }

    public function test_pbb_preview_token_cannot_be_used_by_another_admin(): void
    {
        $first = User::factory()->create(['role' => 'admin']);
        $second = User::factory()->create(['role' => 'admin']);
        $preview = $this->actingAs($first)->postJson(route('dashboard.pbb-tax-objects.import.preview'), [
            'file' => $this->pbbFile(),
        ])->assertOk();

        $this->actingAs($second)->postJson(route('dashboard.pbb-tax-objects.import.commit'), [
            'file' => $this->pbbFile(), 'preview_token' => $preview->json('token'),
        ])->assertUnprocessable();
        $this->assertDatabaseCount('pbb_tax_objects', 0);
    }

    public function test_pbb_commit_requires_review_after_an_intervening_edit(): void
    {
        $service = app(PbbImportService::class);
        $service->commit($service->preview($this->pbbFile(), null), 'synthetic-pbb.csv');
        $user = User::factory()->create(['role' => 'admin']);
        $preview = $this->actingAs($user)->postJson(route('dashboard.pbb-tax-objects.import.preview'), [
            'file' => $this->pbbFile(['nama_wp_sppt' => 'Usulan Impor Sintetis']),
        ])->assertOk();
        $object = PbbTaxObject::query()->firstOrFail();
        $object->update(['nama_wp_sppt' => 'Perubahan Manual Sintetis']);

        $this->actingAs($user)->postJson(route('dashboard.pbb-tax-objects.import.commit'), [
            'file' => $this->pbbFile(['nama_wp_sppt' => 'Usulan Impor Sintetis']),
            'preview_token' => $preview->json('token'),
        ])->assertConflict();
        $this->assertSame('Perubahan Manual Sintetis', $object->fresh()->nama_wp_sppt);
    }

    public function test_pbb_later_chunk_failure_rolls_back_an_earlier_successful_chunk(): void
    {
        $service = app(PbbImportService::class);
        $preview = $service->preview($this->pbbFile(), null);
        $row = $preview['rows'][0];
        $preview['rows'] = [];
        for ($index = 0; $index <= 500; $index++) {
            $next = $row;
            $next['tax_object_data']['nop'] = str_pad((string) ($index + 1), 18, '0', STR_PAD_LEFT);
            $next['tax_object_data']['nop_normalized'] = $next['tax_object_data']['nop'];
            $preview['rows'][] = $next;
        }
        // Deliberately inject a database failure after the first 500-row chunk.
        $preview['rows'][500]['tax_object_data']['nop'] = null;
        $failed = false;
        try {
            $service->commit($preview, 'synthetic-pbb.csv');
        } catch (QueryException) {
            $failed = true;
        }
        $this->assertTrue($failed);
        $this->assertDatabaseCount('pbb_tax_objects', 0);
    }

    public function test_population_sync_failure_rolls_back_residents_households_and_memberships(): void
    {
        $realSync = new PopulationHouseholdSyncService;
        $calls = 0;
        $sync = Mockery::mock(PopulationHouseholdSyncService::class);
        $sync->shouldReceive('sync')->twice()->andReturnUsing(
            function (...$arguments) use ($realSync, &$calls): Household {
                if (++$calls === 2) {
                    throw new \RuntimeException('Synthetic second membership failure.');
                }

                return $realSync->sync(...$arguments);
            },
        );
        $this->app->instance(PopulationHouseholdSyncService::class, $sync);
        $service = app(PopulationImportService::class);
        $preview = $service->preview($this->populationFile());
        $this->assertSame(2, $preview['summary']['valid']);
        $failed = false;
        try {
            $service->commit($preview, 'synthetic-population.csv');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic second membership failure.', $exception->getMessage());
            $failed = true;
        }
        $this->assertTrue($failed);
        $this->assertDatabaseCount('population_records', 0);
        $this->assertDatabaseCount('households', 0);
        $this->assertDatabaseCount('household_members', 0);
        Http::assertNothingSent();
    }

    public function test_population_commit_rejects_a_changed_database_and_preserves_presence_status(): void
    {
        $service = app(PopulationImportService::class);
        $service->commit($service->preview($this->populationFile()), 'synthetic-population.csv');
        $user = User::factory()->create(['role' => 'operator']);
        $preview = $this->actingAs($user)->postJson(route('dashboard.population-records.import.preview'), [
            'file' => $this->populationFile(),
        ])->assertOk();
        $resident = PopulationRecord::query()->where('nik', '0000000000000001')->firstOrFail();
        $resident->update(['nama_lengkap' => 'Perubahan Manual Sintetis', 'status_keberadaan' => 'pindah']);

        $this->actingAs($user)->postJson(route('dashboard.population-records.import'), [
            'file' => $this->populationFile(), 'preview_token' => $preview->json('token'),
        ])->assertConflict();
        $this->assertSame('Perubahan Manual Sintetis', $resident->fresh()->nama_lengkap);
        $this->assertSame('pindah', $resident->fresh()->status_keberadaan);
        $this->assertDatabaseCount('population_import_runs', 0);
        $this->assertDatabaseCount('population_records', 2);
    }

    public function test_population_move_preserves_history_and_has_one_current_membership_after_reimport(): void
    {
        $service = app(PopulationImportService::class);
        $service->commit($service->preview($this->populationFile()), 'synthetic-population.csv');
        $resident = PopulationRecord::query()->where('nik', '0000000000000002')->firstOrFail();
        $sourceId = $resident->currentMembership->household_id;
        $movedFile = $this->populationFile(moveOnly: true);
        $preview = $service->preview($movedFile);
        $this->assertSame('move', $preview['rows'][0]['action']);
        $this->assertSame(1, $service->commit($preview, 'synthetic-population.csv')['residents_moved']);

        $resident = $resident->fresh();
        $this->assertSame('0000000000000099', $resident->no_kk);
        $this->assertSame('0000000000000002', $resident->nik);
        $this->assertSame('meninggal', $resident->status_keberadaan);
        $this->assertDatabaseHas('household_members', [
            'resident_id' => $resident->id, 'household_id' => $sourceId, 'is_current' => false,
        ]);
        $this->assertSame(1, $resident->householdMemberships()->where('is_current', true)->count());
        $this->assertNotNull($resident->householdMemberships()->where('is_current', false)->firstOrFail()->ended_at);

        $again = $service->preview($this->populationFile(moveOnly: true));
        $this->assertSame(1, $service->commit($again, 'synthetic-population.csv')['residents_unchanged']);
        $this->assertSame(2, $resident->householdMemberships()->count());
        $this->assertDatabaseCount('households', 2);
        $this->assertDatabaseCount('population_records', 2);
    }

    public function test_population_proposed_update_detects_another_edit_within_the_same_second(): void
    {
        $this->travelTo(now()->startOfSecond());
        try {
            $service = app(PopulationImportService::class);
            $service->commit($service->preview($this->populationFile()), 'synthetic-population.csv');
            $user = User::factory()->create(['role' => 'operator']);
            $preview = $this->actingAs($user)->postJson(route('dashboard.population-records.import.preview'), [
                'file' => $this->populationFile(headName: 'Usulan Impor Sintetis'),
            ])->assertOk();
            $this->assertSame('update', $preview->json('preview.rows.0.action'));
            $resident = PopulationRecord::query()->where('nik', '0000000000000001')->firstOrFail();
            $resident->update(['nama_lengkap' => 'Perubahan Manual Sintetis']);

            $this->actingAs($user)->postJson(route('dashboard.population-records.import'), [
                'file' => $this->populationFile(headName: 'Usulan Impor Sintetis'),
                'preview_token' => $preview->json('token'),
            ])->assertConflict();
            $this->assertSame('Perubahan Manual Sintetis', $resident->fresh()->nama_lengkap);
            $this->assertDatabaseCount('population_import_runs', 0);
        } finally {
            $this->travelBack();
        }
    }

    public function test_manual_population_create_rolls_back_master_when_household_sync_fails(): void
    {
        $user = User::factory()->create(['role' => 'operator']);
        $this->mock(PopulationHouseholdSyncService::class)
            ->shouldReceive('sync')->once()->andThrow(new \RuntimeException('Synthetic household failure.'));

        $this->actingAs($user)->postJson(route('dashboard.population-records.store'), $this->residentForm())
            ->assertServerError();
        $this->assertDatabaseCount('population_records', 0);
        $this->assertDatabaseCount('households', 0);
        $this->assertDatabaseCount('household_members', 0);
        Http::assertNothingSent();
    }

    public function test_manual_population_update_rolls_back_master_when_household_sync_fails(): void
    {
        $service = app(PopulationImportService::class);
        $service->commit($service->preview($this->populationFile()), 'synthetic-population.csv');
        $resident = PopulationRecord::query()->where('nik', '0000000000000001')->firstOrFail();
        $membershipId = $resident->currentMembership->id;
        $user = User::factory()->create(['role' => 'operator']);
        $this->mock(PopulationHouseholdSyncService::class)
            ->shouldReceive('sync')->once()->andThrow(new \RuntimeException('Synthetic household failure.'));

        $this->actingAs($user)->putJson(route('dashboard.population-records.update', $resident),
            array_replace($this->residentForm(), ['nama_lengkap' => 'Usulan Manual Sintetis', 'status_keberadaan' => 'pindah']))
            ->assertServerError();
        $this->assertSame('Kepala Sintetis', $resident->fresh()->nama_lengkap);
        $this->assertSame('ditemukan', $resident->fresh()->status_keberadaan);
        $this->assertSame($membershipId, $resident->fresh()->currentMembership->id);
        $this->assertDatabaseCount('population_records', 2);
        $this->assertDatabaseCount('households', 1);
        $this->assertDatabaseCount('household_members', 2);
        Http::assertNothingSent();
    }

    private function residentForm(): array
    {
        return [
            'nama_lengkap' => 'Kepala Sintetis', 'nik' => '0000000000000001',
            'no_kk' => '0000000000000001', 'nama_kepala_keluarga' => 'Kepala Sintetis',
            'dusun' => 'Bojongireng', 'status_hubungan' => 'Kepala Keluarga',
            'jenis_kelamin' => 'Laki-laki', 'tempat_lahir' => 'Tempat Uji', 'tanggal_lahir' => '1990-01-01',
            'agama' => 'Islam', 'pendidikan' => 'SD', 'status_keberadaan' => 'ditemukan',
            'jenis_pekerjaan' => 'Petani', 'status_perkawinan' => 'Belum Kawin', 'kewarganegaraan' => 'WNI',
            'alamat' => null, 'rt' => null, 'rw' => null, 'kode_pos' => null,
            'desa' => null, 'kecamatan' => null, 'kabupaten' => null, 'provinsi' => null,
            'no_paspor' => null, 'no_kitas_kitap' => null, 'nama_ayah' => null,
            'nama_ibu' => null, 'golongan_darah' => null,
        ];
    }

    private function pbbFile(array $overrides = []): UploadedFile
    {
        $values = array_replace([
            'nop' => '001234567890123456', 'tax_year' => '2026',
            'nama_wp_sppt' => 'Wajib Pajak Sintetis', 'jalan_wp_sppt' => 'Alamat Pengujian',
            'desa_wp_sppt' => 'Desa Pengujian', 'jalan_op_sppt' => 'Objek Pengujian',
            'pbb_terhutang' => '12.34', 'luas_tanah_sppt' => '10.25', 'luas_bangunan_sppt' => '0',
        ], $overrides);

        return UploadedFile::fake()->createWithContent('synthetic-pbb.csv',
            implode(';', array_keys($values))."\n".implode(';', array_values($values))."\n");
    }

    private function populationFile(bool $moveOnly = false, string $headName = 'Kepala Sintetis'): UploadedFile
    {
        $header = 'no_kk;nik;nama_lengkap;jenis_kelamin;tempat_lahir;tanggal_lahir;dusun;status_hubungan;agama;jenis_pekerjaan;status_perkawinan;kewarganegaraan;status_keberadaan';
        $lines = $moveOnly
            ? ['0000000000000099;0000000000000002;Anggota Sintetis;Laki-laki;Tempat Uji;2000-01-01;Sasak;Kepala Keluarga;Islam;Petani;Belum Kawin;WNI;meninggal']
            : [
                "0000000000000001;0000000000000001;{$headName};Laki-laki;Tempat Uji;1990-01-01;Bojongireng;Kepala Keluarga;Islam;Petani;Belum Kawin;WNI;ditemukan",
                '0000000000000001;0000000000000002;Anggota Sintetis;Laki-laki;Tempat Uji;2000-01-01;Bojongireng;Anak;Islam;Petani;Belum Kawin;WNI;meninggal',
            ];

        return UploadedFile::fake()->createWithContent('synthetic-population.csv', $header."\n".implode("\n", $lines)."\n");
    }
}
