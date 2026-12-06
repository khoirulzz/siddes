<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StagingMigrationWriteTest extends TestCase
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

    public static function formats(): array
    {
        return ['CSV' => ['csv'], 'Excel' => ['xlsx']];
    }

    #[DataProvider('formats')]
    public function test_population_import_preview_and_commit(string $format): void
    {
        $user = User::factory()->create(['role' => 'operator']);
        $row = ['no_kk' => '0000000000000001', 'nik' => '0000000000000001', 'nama_lengkap' => 'Warga Sintetis', 'jenis_kelamin' => 'Laki-laki', 'tempat_lahir' => 'Tempat Uji', 'tanggal_lahir' => '1990-01-01', 'dusun' => 'Bojongireng', 'status_hubungan' => 'Kepala Keluarga', 'agama' => 'Islam', 'jenis_pekerjaan' => 'Petani', 'status_perkawinan' => 'Belum Kawin', 'kewarganegaraan' => 'WNI', 'status_keberadaan' => 'ditemukan'];
        $file = $this->makeFile($format, $row);
        try {
            $preview = $this->actingAs($user)->postJson(route('dashboard.population-records.import.preview'), ['file' => $file]);
            $preview->assertOk()->assertJsonPath('preview.summary.valid', 1)->assertJsonPath('preview.summary.invalid', 0);
            $this->postJson(route('dashboard.population-records.import'), ['file' => $file, 'preview_token' => $preview->json('token')])->assertOk()->assertJsonPath('result.residents_created', 1);
            $this->assertDatabaseHas('population_records', ['nik' => '0000000000000001', 'no_kk' => '0000000000000001']);
            $this->assertDatabaseCount('households', 1);
            $this->assertDatabaseCount('household_members', 1);
            Http::assertNothingSent();
        } finally {
            if ($format === 'xlsx' && is_file($file->getRealPath())) { unlink($file->getRealPath()); }
        }
    }

    #[DataProvider('formats')]
    public function test_pbb_import_preview_and_commit(string $format): void
    {
        $user = User::factory()->create(['role' => 'operator']);
        $row = ['nop' => '001234567890123456', 'tax_year' => '2026', 'nama_wp_sppt' => 'Wajib Pajak Sintetis', 'jalan_wp_sppt' => 'Alamat Uji', 'desa_wp_sppt' => 'Desa Uji', 'jalan_op_sppt' => 'Objek Uji', 'pbb_terhutang' => '12.34', 'luas_tanah_sppt' => '10.25', 'luas_bangunan_sppt' => '0'];
        $file = $this->makeFile($format, $row);
        try {
            $preview = $this->actingAs($user)->postJson(route('dashboard.pbb-tax-objects.import.preview'), ['file' => $file]);
            $preview->assertOk()->assertJsonPath('preview.summary.valid', 1)->assertJsonPath('preview.summary.invalid', 0);
            $this->postJson(route('dashboard.pbb-tax-objects.import.commit'), ['file' => $file, 'preview_token' => $preview->json('token')])->assertOk()->assertJsonPath('result.inserted', 1);
            $this->assertDatabaseHas('pbb_tax_objects', ['nop' => '001234567890123456', 'nop_normalized' => '001234567890123456', 'tax_year' => 2026]);
            Http::assertNothingSent();
        } finally {
            if ($format === 'xlsx' && is_file($file->getRealPath())) { unlink($file->getRealPath()); }
        }
    }

    public function test_manual_population_create_persists_household(): void
    {
        $user = User::factory()->create(['role' => 'operator']);
        $payload = ['nama_lengkap' => 'Warga Sintetis', 'nik' => '0000000000000001', 'no_kk' => '0000000000000001', 'nama_kepala_keluarga' => 'Warga Sintetis', 'dusun' => 'Bojongireng', 'status_hubungan' => 'Kepala Keluarga', 'jenis_kelamin' => 'Laki-laki', 'tempat_lahir' => 'Tempat Uji', 'tanggal_lahir' => '1990-01-01', 'agama' => 'Islam', 'pendidikan' => 'SD', 'status_keberadaan' => 'ditemukan', 'jenis_pekerjaan' => 'Petani', 'status_perkawinan' => 'Belum Kawin', 'kewarganegaraan' => 'WNI'];
        $this->actingAs($user)->postJson(route('dashboard.population-records.store'), $payload)->assertRedirect(route('dashboard.population-records.index'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('population_records', ['nik' => '0000000000000001', 'no_kk' => '0000000000000001']);
        $this->assertDatabaseCount('households', 1);
        $this->assertDatabaseCount('household_members', 1);
        Http::assertNothingSent();
    }

    private function makeFile(string $format, array $row): UploadedFile
    {
        if ($format === 'csv') {
            return UploadedFile::fake()->createWithContent('synthetic.csv', implode(';', array_keys($row))."\n".implode(';', array_values($row))."\n");
        }

        $path = tempnam(sys_get_temp_dir(), 'sid-xlsx-');
        $book = new Spreadsheet;
        foreach (array_values(array_keys($row)) as $i => $name) {
            $column = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $book->getActiveSheet()->setCellValueExplicit($column.'1', $name, DataType::TYPE_STRING);
            $book->getActiveSheet()->setCellValueExplicit($column.'2', $row[$name], DataType::TYPE_STRING);
        }
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        return new UploadedFile($path, 'synthetic.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
