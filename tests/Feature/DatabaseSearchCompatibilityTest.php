<?php

namespace Tests\Feature;

use App\Models\ComplaintReport;
use App\Models\Household;
use App\Models\LandRecord;
use App\Models\LandTransaction;
use App\Models\LandTransactionFile;
use App\Models\LetterServiceRequest;
use App\Models\PbbPaymentRequest;
use App\Models\PbbTaxObject;
use App\Models\PopulationRecord;
use App\Models\User;
use App\Models\VillageActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DatabaseSearchCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['visitor_statistics.enabled' => false]);
        Cache::flush();
        Storage::fake('public');
        Http::preventStrayRequests();
        $user = new User(['name' => 'Synthetic Search Tester', 'email' => 'search@example.test', 'role' => 'admin']);
        $user->id = 42;
        $this->actingAs($user);
    }

    public static function searchPages(): array
    {
        return [
            'resident' => ['population-records.index', ['view' => 'individual'], 'resident', 'items', 'q'],
            'household' => ['population-records.index', ['view' => 'kk'], 'household', 'households', 'q'],
            'tax object' => ['pbb-tax-objects.index', [], 'tax', 'taxObjects', 'q'],
            'payment' => ['pbb-payment-requests.index', [], 'payment', 'items', 'q'],
            'land' => ['land-records.index', [], 'land', 'items', 'q'],
            'transaction' => ['land-transactions.index', [], 'transaction', 'items', 'q'],
            'history' => ['land-transactions.history', [], 'transaction', 'items', 'name'],
            'related file' => ['land-transactions.archives', ['kind' => 'image'], 'file', 'items', 'q'],
            'activity' => ['village-activities.index', [], 'activity', 'items', 'q'],
            'letter archive' => ['service-archives.index', ['type' => 'surat'], 'letter', 'items', 'q'],
            'payment archive' => ['service-archives.index', ['type' => 'pbb'], 'payment', 'items', 'q'],
            'complaint archive' => ['service-archives.index', ['type' => 'pengaduan'], 'complaint', 'items', 'q'],
        ];
    }

    #[DataProvider('searchPages')]
    public function test_search_ignores_case_and_preserves_filters(string $route, array $filters, string $kind, string $dataKey, string $parameter): void
    {
        $target = $this->record($kind, 'SeRuNi', 1);
        $this->record($kind, 'Bukan target', 2);
        $url = route('dashboard.'.$route, $filters + [$parameter => 'seruni']);
        $items = $this->get($url)->assertOk()->viewData($dataKey);
        $this->assertSame([$target->id], $items->pluck('id')->all());
        $this->assertSame(1, $items->total());
        $none = $this->get(route('dashboard.'.$route, $filters + [$parameter => 'tidakada']))->assertOk()->viewData($dataKey);
        $this->assertSame(0, $none->total());
        Http::assertNothingSent();
    }

    public function test_accented_name_search_matches_the_existing_mysql_behavior(): void
    {
        $target = $this->record('activity', 'Séruni', 1);
        $this->record('activity', 'Bukan target', 2);
        foreach (['seruni', 'SÉRUNI', "Se\u{0301}runi"] as $keyword) {
            $items = $this->get(route('dashboard.village-activities.index', ['q' => $keyword]))->assertOk()->viewData('items');
            $this->assertSame([$target->id], $items->pluck('id')->all());
        }
    }

    public function test_wildcards_empty_search_and_backslash_are_consistent(): void
    {
        $target = $this->record('activity', 'Folder C:\\Arsip', 1);
        $this->record('activity', 'Folder CabArsip', 2);
        $all = $this->get(route('dashboard.village-activities.index', ['q' => ' ']))->assertOk()->viewData('items');
        $this->assertSame(2, $all->total());
        foreach (['%', 'Folder%Arsip', 'Folder C_%'] as $pattern) {
            $items = $this->get(route('dashboard.village-activities.index', ['q' => $pattern]))->assertOk()->viewData('items');
            $this->assertSame(2, $items->total());
        }
        $items = $this->get(route('dashboard.village-activities.index', ['q' => 'C:\\Arsip']))->assertOk()->viewData('items');
        $this->assertSame([$target->id], $items->pluck('id')->all());
        $none = $this->get(route('dashboard.village-activities.index', ['q' => "' OR 1=1 --"]))->assertOk()->viewData('items');
        $this->assertSame(0, $none->total());
    }

    public function test_numeric_identifiers_keep_leading_zeroes_in_search_and_exact_lookup(): void
    {
        $target = $this->record('resident', 'Warga sintetis', 1);
        $this->record('resident', 'Warga lain', 2);
        $items = $this->get(route('dashboard.population-records.index', ['view' => 'individual', 'q' => '0000000000000001']))
            ->assertOk()->viewData('items');
        $this->assertSame([$target->id], $items->pluck('id')->all());
        $this->assertSame('0000000000000001', $items->first()->nik);
        $this->getJson('/api/v1/check-nik?nik=0000000000000001')->assertOk()->assertJsonPath('nik', '0000000000000001');
        $this->getJson('/api/v1/check-nik?nik=1')->assertUnprocessable();
        $transaction = $this->record('transaction', 'Pihak sintetis', 1);
        $items = $this->get(route('dashboard.land-transactions.history', ['page' => '0001']))->assertOk()->viewData('items');
        $this->assertSame([$transaction->id], $items->pluck('id')->all());
        $none = $this->get(route('dashboard.land-transactions.history', ['page' => '1']))->assertOk()->viewData('items');
        $this->assertSame(0, $none->total());
    }

    public function test_nullable_submitted_dates_sort_after_newer_records(): void
    {
        $undated = $this->record('payment', 'Tanpa tanggal', 1);
        $undated->update(['submitted_at' => null]);
        $dated = $this->record('payment', 'Ada tanggal', 2);
        foreach ([['pbb-payment-requests.index', []], ['service-archives.index', ['type' => 'pbb']]] as [$route, $filters]) {
            $items = $this->get(route('dashboard.'.$route, $filters))->assertOk()->viewData('items');
            $this->assertSame([$dated->id, $undated->id], $items->pluck('id')->all());
        }
    }

    public function test_category_groups_and_options_preserve_mysql_case_and_accent_equivalence(): void
    {
        foreach (['Sosial', 'sósial', 'SOSIAL '] as $index => $category) {
            $this->record('activity', 'Kegiatan sintetis', $index + 1)->update(['category' => $category]);
        }
        $admin = $this->get(route('dashboard.village-activities.index'))->assertOk();
        $this->assertSame(['Sosial'], $admin->viewData('categorySummary')->pluck('category')->all());
        $this->assertSame([3], $admin->viewData('categorySummary')->pluck('total')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(['Sosial'], $admin->viewData('categoryOptions')->all());
        foreach ([['home', 'activitiesChart'], ['information.activities', 'categoryChart'], ['dashboard.index', 'activitiesChart']] as [$route, $key]) {
            $chart = $this->get(route($route))->assertOk()->viewData($key);
            $this->assertSame(['Sosial'], $chart['labels']->all());
            $this->assertSame([3], $chart['data']->map(fn ($n) => (int) $n)->all());
        }
        $filtered = $this->get(route('dashboard.village-activities.index', ['category' => 'SOSIAL', 'status' => 'perencanaan']))
            ->assertOk()->viewData('items');
        $this->assertSame(3, $filtered->total());
        $literal = $this->get(route('dashboard.village-activities.index', ['category' => 'Sos%']))->assertOk()->viewData('items');
        $this->assertSame(0, $literal->total());
    }

    public function test_resident_sorting_ignores_case_and_accents_with_stable_ties(): void
    {
        $first = $this->record('resident', 'álfa', 1);
        $last = $this->record('resident', 'Beta', 2);
        $second = $this->record('resident', 'ALFA', 3);
        $items = $this->get(route('dashboard.population-records.index', ['view' => 'individual']))->assertOk()->viewData('items');
        $this->assertSame([$first->id, $second->id, $last->id], $items->pluck('id')->all());
        $this->assertSame(['álfa', 'ALFA', 'Beta'], $items->pluck('nama_lengkap')->all());
    }

    public function test_land_sorting_puts_null_first_and_options_merge_equivalent_labels(): void
    {
        $null = $this->record('land', 'Tanpa dusun', 1);
        $last = $this->record('land', 'Objek Z', 2);
        $first = $this->record('land', 'Objek A', 3);
        $null->update(['location' => 'Zulu']);
        $last->update(['hamlet' => 'Sasak', 'location' => 'Zulu', 'category' => 'Tanah']);
        $first->update(['hamlet' => 'sásak ', 'location' => 'Alfa', 'category' => 'tánah']);
        $response = $this->get(route('dashboard.land-records.index'))->assertOk();
        $this->assertSame([$null->id, $first->id, $last->id], $response->viewData('items')->pluck('id')->all());
        $this->assertSame(['Sasak'], $response->viewData('hamletOptions')->all());
        $this->assertSame(['Tanah'], $response->viewData('categorySummary')->pluck('category')->all());
        $this->assertSame([3], $response->viewData('categorySummary')->pluck('total')->map(fn ($n) => (int) $n)->all());
    }

    public function test_latest_operator_listing_puts_legacy_null_created_dates_last(): void
    {
        $legacy = User::factory()->create(['name' => 'Operator sintetis lama', 'email' => 'old-operator@example.test', 'role' => 'operator']);
        DB::table('users')->where('id', $legacy->id)->update(['created_at' => null]);
        $recent = User::factory()->create(['name' => 'Operator sintetis baru', 'email' => 'new-operator@example.test', 'role' => 'operator']);
        $items = $this->get(route('dashboard.operators.index'))->assertOk()->viewData('items');
        $this->assertSame([$recent->id, $legacy->id], $items->pluck('id')->all());
    }

    private function record(string $kind, string $name, int $serial): Model
    {
        $number = str_pad((string) $serial, 16, '0', STR_PAD_LEFT);

        return match ($kind) {
            'resident' => PopulationRecord::create([
                'full_name' => $name, 'nama_lengkap' => $name, 'nik' => $number, 'nkk' => $number, 'no_kk' => $number,
                'birth_place' => 'Lokasi sintetis', 'birth_date' => '2000-01-01', 'gender' => 'Laki-laki',
                'hamlet' => 'Bojongireng', 'dusun' => 'Bojongireng', 'religion' => 'Islam', 'occupation' => 'Petani',
            ]),
            'household' => Household::create(['no_kk' => $number, 'nama_kepala_keluarga' => $name, 'dusun' => 'Bojongireng']),
            'tax' => PbbTaxObject::create([
                'nop' => '00'.$number, 'tax_year' => 2026, 'tax_name' => $name, 'nama_wp_sppt' => $name,
                'tax_address' => 'Alamat sintetis', 'amount_due' => '10.25', 'status' => 'Belum Lunas',
            ]),
            'payment' => PbbPaymentRequest::create([
                'ticket_code' => 'PBB-SYN-'.$serial, 'applicant_name' => $name, 'nik' => $number, 'phone' => '080000000000',
                'nop' => '00'.$number, 'tax_year' => 2026, 'amount_due' => '10.25',
                'status' => 'Diajukan', 'submitted_at' => '2026-01-02 00:00:00',
            ]),
            'land' => LandRecord::create(['location' => 'Lokasi sintetis', 'category' => 'Tanah', 'owner_name' => $name]),
            'transaction' => LandTransaction::create([
                'transaction_number' => 'SYN-'.$serial, 'transaction_date' => '2026-01-02', 'transaction_type' => 'jual_beli',
                'party_a_name' => $name, 'party_a_page' => str_pad((string) $serial, 4, '0', STR_PAD_LEFT),
                'party_b_name' => 'Pihak lain', 'party_b_page' => '0099', 'land_object' => 'Objek sintetis',
            ]),
            'file' => LandTransactionFile::create([
                'land_transaction_id' => $this->record('transaction', $name, $serial)->id,
                'file_path' => 'synthetic/'.$serial.'.jpg', 'original_name' => 'gambar.jpg', 'mime_type' => 'image/jpeg',
            ]),
            'activity' => VillageActivity::create([
                'title' => $name, 'slug' => 'synthetic-'.$serial, 'category' => 'Sosial',
                'activity_date' => '2026-01-02', 'location' => 'Lokasi sintetis', 'budget' => '1.25',
            ]),
            'letter' => LetterServiceRequest::create([
                'ticket_number' => 'LTR-SYN-'.$serial, 'nik' => $number, 'phone' => '080000000000', 'letter_type' => 'sktm',
                'applicant_name' => $name, 'status' => 'Selesai', 'submitted_at' => '2026-01-02 00:00:00',
            ]),
            'complaint' => ComplaintReport::create([
                'ticket_code' => 'PGD-SYN-'.$serial, 'reporter_name' => $name, 'phone' => '080000000000',
                'subject' => 'Subjek sintetis', 'category' => 'Umum', 'description' => 'Deskripsi sintetis', 'status' => 'Diterima',
            ]),
        };
    }
}
