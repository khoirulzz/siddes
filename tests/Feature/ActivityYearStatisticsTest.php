<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VillageActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ActivityYearStatisticsTest extends TestCase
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

    public function test_public_charts_group_calendar_years_and_keep_decimal_budgets(): void
    {
        $this->seedActivities();

        foreach (['home' => 'budgetChart', 'information.activities' => 'budgetYearChart'] as $route => $key) {
            $chart = $this->get(route($route))->assertOk()->viewData($key);
            $this->assertChart($chart, [2024, 2025, 2026, 2027], [100.25, 306, 0, 0]);
        }

        Http::assertNothingSent();
    }

    public function test_dashboard_chart_preserves_year_order_and_null_budget_semantics(): void
    {
        $this->seedActivities();
        $this->actingAs($this->user('admin'));
        $chart = $this->get(route('dashboard.index'))->assertOk()->viewData('budgetChart');

        $this->assertSame([2024, 2025, 2026, 2027], $chart['labels']->all());
        $this->assertEqualsWithDelta(100.25, (float) $chart['data'][0], 0.00001);
        $this->assertEqualsWithDelta(306, (float) $chart['data'][1], 0.00001);
        $this->assertNull($chart['data'][2]);
        $this->assertEqualsWithDelta(0, (float) $chart['data'][3], 0.00001);
        Http::assertNothingSent();
    }

    public function test_admin_summary_and_year_options_are_consistent(): void
    {
        $this->seedActivities();
        $this->actingAs($this->user('admin'));
        $response = $this->get(route('dashboard.village-activities.index'))->assertOk();

        $response->assertViewHas('totalItems', 7)->assertViewHas('withBudget', 6)->assertViewHas('withoutBudget', 1);
        $this->assertEqualsWithDelta(406.25, $response->viewData('totalBudget'), 0.00001);
        $this->assertSame(['2027', '2026', '2025', '2024'], $response->viewData('yearOptions')->all());
        $summary = $response->viewData('yearlyBudgetSummary');
        $this->assertChart(['labels' => $summary->pluck('year'), 'data' => $summary->pluck('total_budget')],
            [2024, 2025, 2026, 2027], [100.25, 306, 0, 0]);
    }

    public function test_admin_year_filter_combines_with_category_status_and_keyword(): void
    {
        $this->seedActivities();
        $this->actingAs($this->user('operator'));
        $filters = ['year' => '2025', 'category' => 'Infrastruktur', 'status' => 'Selesai', 'q' => 'Kegiatan'];
        $response = $this->get(route('dashboard.village-activities.index', $filters))->assertOk();

        $response->assertViewHas('totalItems', 2)->assertViewHas('withBudget', 2)->assertViewHas('withoutBudget', 0);
        foreach ($filters as $key => $value) {
            $this->assertSame($value, $response->viewData('filters')[$key]);
        }
        $this->assertEqualsWithDelta(300.75, $response->viewData('totalBudget'), 0.00001);
        $this->assertSame(['activity-3', 'activity-2'], $response->viewData('items')->pluck('slug')->all());
        $summary = $response->viewData('yearlyBudgetSummary');
        $this->assertChart(['labels' => $summary->pluck('year'), 'data' => $summary->pluck('total_budget')], [2025], [300.75]);
        // Options remain global so the user can switch to another year.
        $this->assertSame(['2027', '2026', '2025', '2024'], $response->viewData('yearOptions')->all());
    }

    public function test_invalid_year_is_ignored_and_unmatched_year_returns_empty_totals(): void
    {
        $this->seedActivities();
        $this->actingAs($this->user('admin'));

        $invalid = $this->get(route('dashboard.village-activities.index', ['year' => '2025 OR 1=1']))->assertOk();
        $invalid->assertViewHas('totalItems', 7);
        $this->assertEqualsWithDelta(406.25, $invalid->viewData('totalBudget'), 0.00001);

        $empty = $this->get(route('dashboard.village-activities.index', ['year' => '2030']))->assertOk();
        $empty->assertViewHas('totalItems', 0)->assertViewHas('withBudget', 0)->assertViewHas('withoutBudget', 0);
        $this->assertSame(0.0, $empty->viewData('totalBudget'));
        $this->assertCount(0, $empty->viewData('items'));
        $this->assertCount(0, $empty->viewData('yearlyBudgetSummary'));
        $this->assertSame(['2027', '2026', '2025', '2024'], $empty->viewData('yearOptions')->all());
    }

    public function test_empty_database_returns_empty_charts_and_options(): void
    {
        foreach (['home' => 'budgetChart', 'information.activities' => 'budgetYearChart'] as $route => $key) {
            $this->assertChart($this->get(route($route))->assertOk()->viewData($key), [], []);
        }

        $this->actingAs($this->user('admin'));
        $this->assertChart($this->get(route('dashboard.index'))->assertOk()->viewData('budgetChart'), [], []);
        $admin = $this->get(route('dashboard.village-activities.index'))->assertOk();
        $admin->assertViewHas('totalItems', 0)->assertViewHas('withBudget', 0)->assertViewHas('withoutBudget', 0);
        $this->assertSame(0.0, $admin->viewData('totalBudget'));
        $this->assertCount(0, $admin->viewData('yearOptions'));
        $this->assertCount(0, $admin->viewData('yearlyBudgetSummary'));
    }

    public function test_activity_year_endpoints_remain_protected_for_guests(): void
    {
        $this->get(route('dashboard.index'))->assertRedirect(route('login'));
        $this->get(route('dashboard.village-activities.index'))->assertRedirect(route('login'));
        Http::assertNothingSent();
    }

    private function user(string $role): User
    {
        $user = new User(['name' => 'Synthetic Activity Tester', 'email' => 'activity@example.test', 'role' => $role]);
        $user->id = 42;

        return $user;
    }

    private function seedActivities(): void
    {
        foreach ([
            ['2024-02-29', '0.00', 'Infrastruktur', 'Selesai'],
            ['2024-12-31', '100.25', 'Infrastruktur', 'Selesai'],
            ['2025-01-01', '200.10', 'Infrastruktur', 'Selesai'],
            ['2025-12-31', '100.65', 'Infrastruktur', 'Selesai'],
            ['2025-06-01', '5.25', 'Sosial', 'Perencanaan'],
            ['2026-01-01', null, 'Infrastruktur', 'Perencanaan'],
            ['2027-01-01', '0.00', 'Infrastruktur', 'Selesai'],
        ] as $index => [$date, $budget, $category, $status]) {
            VillageActivity::create([
                'title' => 'Kegiatan sintetis '.$index,
                'slug' => 'activity-'.$index,
                'activity_date' => $date,
                'budget' => $budget,
                'category' => $category,
                'status' => $status,
                'location' => 'Lokasi pengujian',
            ]);
        }
    }

    private function assertChart(array $chart, array $years, array $totals): void
    {
        $this->assertSame($years, $chart['labels']->all());
        $this->assertCount(count($totals), $chart['data']);
        foreach ($totals as $index => $total) {
            $this->assertEqualsWithDelta($total, (float) $chart['data'][$index], 0.00001);
        }
    }
}
