<?php

namespace Tests\Feature;

use App\Models\PopulationRecord;
use App\Models\User;
use App\Support\PopulationStatHelper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PopulationStatisticsCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['visitor_statistics.enabled' => false]);
        Cache::flush();
        Http::preventStrayRequests();
        $user = new User(['name' => 'Synthetic Statistics Tester', 'email' => 'statistics@example.test', 'role' => 'admin']);
        $user->id = 42;
        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_age_boundaries_use_the_application_date_and_exclude_future_births(): void
    {
        $today = CarbonImmutable::parse('2026-03-01 12:00:00', 'UTC');
        $this->travelTo($today);
        $expected = [];
        foreach (PopulationStatHelper::AGE_BRACKETS as $index => $bracket) {
            $ages = $bracket['max'] === null ? [$bracket['min']] : [$bracket['min'], $bracket['max']];
            foreach ($ages as $age) {
                $this->resident(['tanggal_lahir' => $today->subYears($age)->toDateString()]);
            }
            $expected[$index] = count($ages);
        }
        $this->resident(['tanggal_lahir' => '2020-03-02']); // Still five: birthday is tomorrow.
        $expected[0]++;
        $this->resident(['tanggal_lahir' => '2026-03-02']); // Invalid future date must not count as age zero.
        $this->resident(['tanggal_lahir' => '2006-03-01', 'status_keberadaan' => 'pindah']);

        $this->assertAgeCharts($expected);
    }

    public function test_leap_day_birthdays_and_legacy_birth_date_fallback(): void
    {
        $this->resident(['birth_date' => '2024-02-29', 'tanggal_lahir' => null]);
        $this->resident(['birth_date' => '2024-02-28', 'tanggal_lahir' => null]);
        $this->resident(['birth_date' => '2024-03-01', 'tanggal_lahir' => null]);
        $this->travelTo(CarbonImmutable::parse('2030-02-28 12:00:00', 'UTC'));
        $this->assertAgeCharts([2, 1, 0, 0, 0, 0, 0, 0, 0]);
        $this->travelTo(CarbonImmutable::parse('2030-03-01 12:00:00', 'UTC'));
        $this->assertAgeCharts([0, 3, 0, 0, 0, 0, 0, 0, 0]);
    }

    public function test_education_case_blank_fallback_and_unknown_buckets_keep_their_counts(): void
    {
        foreach ([['SMA', null], ['smá', null], ['SD', ''], ['SD', '   '], ['SD', 'sma'], ['sd', null], ['SMK', null], ['Magister', null], ['', null], ['Tidak dikenal', null]] as [$education, $update]) {
            $this->resident(['pendidikan' => $education, 'pendidikan_update' => $update]);
        }
        $expected = [3, 0, 4, 0, 0, 0, 1, 0, 2];
        $public = $this->get(route('information.population'))->assertOk()->viewData('educationSummary');
        $this->assertSame($expected, $public['data']);
        $this->getJson(route('dashboard.population-records.statistics'))->assertOk()->assertJsonPath('education.data', $expected);
        Http::assertNothingSent();
    }

    public function test_hamlet_and_gender_variants_keep_totals_and_the_first_original_label(): void
    {
        $this->resident(['dusun' => 'Bojongireng', 'jenis_kelamin' => 'laki-laki']);
        $this->resident(['dusun' => 'bojongiréng ', 'jenis_kelamin' => 'PEREMPUAN', 'gender' => 'Perempuan']);
        $this->resident(['dusun' => 'BOJONGIRENG', 'jenis_kelamin' => null, 'gender' => 'Laki-laki']);

        $response = $this->get(route('information.population'))->assertOk();
        $this->assertSame(3, $response->viewData('totalResidents'));
        $this->assertSame(['Laki-laki' => 2, 'Perempuan' => 1], $response->viewData('genderSummary'));
        $groups = $response->viewData('summaryByHamlet');
        $this->assertCount(1, $groups);
        $this->assertSame('Bojongireng', $groups->first()->hamlet_name);
        $this->assertSame([3, 2, 1], [$groups->first()->total, $groups->first()->male_total, $groups->first()->female_total]);
        $this->getJson(route('dashboard.population-records.statistics', ['hamlet' => 'Bojongireng']))
            ->assertOk()->assertJsonPath('hamlets.labels', ['Bojongireng'])
            ->assertJsonPath('hamlets.data', [3])->assertJsonPath('genders.data', [2, 1]);
        Http::assertNothingSent();
    }

    private function assertAgeCharts(array $expected): void
    {
        $public = $this->get(route('information.population'))->assertOk()->viewData('ageSummary');
        $this->assertSame($expected, $public['data']);
        $this->getJson(route('dashboard.population-records.statistics'))->assertOk()->assertJsonPath('ages.data', $expected);
    }

    private function resident(array $overrides): PopulationRecord
    {
        $serial = PopulationRecord::count() + 1;
        $number = str_pad((string) $serial, 16, '0', STR_PAD_LEFT);

        return PopulationRecord::create(array_replace([
            'full_name' => 'Warga sintetis '.$serial, 'nik' => $number, 'nkk' => $number,
            'birth_place' => 'Lokasi sintetis', 'birth_date' => '1950-01-01', 'gender' => 'Laki-laki',
            'hamlet' => 'Bojongireng', 'dusun' => 'Bojongireng', 'religion' => 'Islam', 'occupation' => 'Petani',
        ], $overrides));
    }
}
