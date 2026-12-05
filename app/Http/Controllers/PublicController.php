<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Gallery;
use App\Models\LandRecord;
use App\Models\News;
use App\Models\PopulationRecord;
use App\Models\VillageStaff;
use App\Models\VillageActivity;
use App\Support\DatabaseExpressions;
use App\Support\PopulationStatHelper;
use App\Support\PublicMedia;
use App\Support\TextSearch;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PublicController extends Controller
{
    public function home()
    {
        $populationSummary = TextSearch::counts(PopulationRecord::query()->active(), 'hamlet');

        $activityCategorySummary = TextSearch::counts(VillageActivity::query(), 'category')->pluck('total', 'category');

        $activityYear = DatabaseExpressions::activityYear();
        $activityBudgetSummary = VillageActivity::query()
            ->selectRaw("{$activityYear} as year, COALESCE(SUM(budget), 0) as total_budget")
            ->whereNotNull('activity_date')
            ->groupByRaw($activityYear)
            ->orderByRaw($activityYear)
            ->pluck('total_budget', 'year');

        return view('public.home', [
            'news' => News::published()->latest('published_at')->take(4)->get(),
            'announcements' => Announcement::active()->latestNullable()->take(2)->get(),
            'galleries' => Gallery::latestNullable()->take(5)->get(),
            'populationChart' => [
                'labels' => $populationSummary->pluck('hamlet'),
                'data' => $populationSummary->pluck('total'),
            ],
            'activitiesChart' => [
                'labels' => $activityCategorySummary->keys()->values(),
                'data' => $activityCategorySummary->values(),
            ],
            'budgetChart' => [
                'labels' => $activityBudgetSummary->keys()->values(),
                'data' => $activityBudgetSummary->values(),
            ],
        ]);
    }

    public function profile()
    {
        $headPhotoValue = trim((string) config('village.head_photo_url', ''));
        $headPhoto = PublicMedia::toUrl($headPhotoValue) ?: ($headPhotoValue !== '' ? $headPhotoValue : null);
        $villageHead = [
            'name' => trim((string) config('village.head_name', 'ABDUL HADI')),
            'position' => trim((string) config('village.head_position', 'Kepala Desa Lambanggelun')),
            'photo' => $headPhoto ?: 'https://i.pravatar.cc/300?img=11',
        ];

        $staffMembers = VillageStaff::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (VillageStaff $member): array => [
                'name' => $member->name,
                'position' => $member->position,
                'photo' => $member->photo_url ?: 'https://i.pravatar.cc/300?img=11',
            ])
            ->values()
            ->all();

        if ($staffMembers === []) {
            $staffMembers = [
                ['name' => 'Ulum Prasetyo', 'position' => 'Kepala Desa', 'photo' => 'https://i.pravatar.cc/300?img=11'],
                ['name' => 'Nanik Wulandari', 'position' => 'Sekretaris Desa', 'photo' => 'https://i.pravatar.cc/300?img=20'],
                ['name' => 'Rizal Maulana', 'position' => 'Kaur Tata Usaha dan Umum', 'photo' => 'https://i.pravatar.cc/300?img=15'],
                ['name' => 'Dewi Kartika', 'position' => 'Kaur Keuangan', 'photo' => 'https://i.pravatar.cc/300?img=25'],
                ['name' => 'Arif Setiawan', 'position' => 'Kaur Perencanaan', 'photo' => 'https://i.pravatar.cc/300?img=14'],
                ['name' => 'Siti Maesaroh', 'position' => 'Kasi Pemerintahan', 'photo' => 'https://i.pravatar.cc/300?img=32'],
                ['name' => 'Bagus Rahmad', 'position' => 'Kasi Kesejahteraan', 'photo' => 'https://i.pravatar.cc/300?img=18'],
                ['name' => 'Lina Marlina', 'position' => 'Kasi Pelayanan', 'photo' => 'https://i.pravatar.cc/300?img=27'],
                ['name' => 'Ahmad Fauzi', 'position' => 'Kepala Dusun Bojongireng', 'photo' => 'https://i.pravatar.cc/300?img=12'],
                ['name' => 'Rohman Hakim', 'position' => 'Kepala Dusun Panumbangan', 'photo' => 'https://i.pravatar.cc/300?img=13'],
                ['name' => 'Mochammad Ridwan', 'position' => 'Kepala Dusun Mandelun', 'photo' => 'https://i.pravatar.cc/300?img=16'],
                ['name' => 'Budi Santoso', 'position' => 'Kepala Dusun Sasak', 'photo' => 'https://i.pravatar.cc/300?img=17'],
                ['name' => 'Slamet Riyadi', 'position' => 'Kepala Dusun Simendem', 'photo' => 'https://i.pravatar.cc/300?img=19'],
            ];
        }

        return view('public.profile', [
            'villagePhotos' => config('village.profile_gallery_images', []),
            'villageHead' => $villageHead,
            'staffMembers' => $staffMembers,
        ]);
    }

    public function population()
    {
        $population = PopulationRecord::query()->active();
        $gender = TextSearch::genderExpression($population->getConnection());
        $summaryByHamlet = TextSearch::aggregate($population, 'COALESCE(dusun, hamlet)', 'hamlet_name', [
            'total' => 'COUNT(*)',
            'male_total' => "SUM(CASE WHEN {$gender} = 'Laki-laki' THEN 1 ELSE 0 END)",
            'female_total' => "SUM(CASE WHEN {$gender} = 'Perempuan' THEN 1 ELSE 0 END)",
        ]);
        $genderSummary = TextSearch::aggregate($population, $gender, 'gender_name', ['total' => 'COUNT(*)'])
            ->pluck('total', 'gender_name');

        $ageSummaryResult = PopulationRecord::query()->active()
            ->selectRaw(PopulationStatHelper::buildAgeSqlCases())
            ->first();

        $educationRawResult = TextSearch::aggregate(
            $population,
            "COALESCE(NULLIF(RTRIM(pendidikan_update), ''), pendidikan)",
            'pendidikan',
            ['total' => 'COUNT(*)'],
        );

        return view('public.information.population', [
            'totalResidents' => (int) $summaryByHamlet->sum('total'),
            'summaryByHamlet' => $summaryByHamlet,
            'genderSummary' => [
                'Laki-laki' => (int) ($genderSummary['Laki-laki'] ?? 0),
                'Perempuan' => (int) ($genderSummary['Perempuan'] ?? 0),
            ],
            'ageSummary' => PopulationStatHelper::formatAgeAggregation($ageSummaryResult),
            'educationSummary' => PopulationStatHelper::buildEducationSummary($educationRawResult),
        ]);
    }

    public function land()
    {
        $summary = LandRecord::query()
            ->selectRaw('COUNT(*) as total_records, COALESCE(SUM(area_m2), 0) as total_area')
            ->first();

        $categorySummary = TextSearch::counts(LandRecord::query(), 'category', true);
        $statusSummary = TextSearch::counts(LandRecord::query(), 'status', true);

        return view('public.information.land', [
            'totalRecords' => (int) ($summary?->total_records ?? 0),
            'totalArea' => (float) ($summary?->total_area ?? 0),
            'categorySummary' => $categorySummary,
            'statusSummary' => $statusSummary,
        ]);
    }

    public function activities()
    {
        $activities = VillageActivity::query()
            ->orderByDesc('activity_date')
            ->orderByDesc('id')
            ->paginate(12)
            ->withQueryString();

        $summary = VillageActivity::query()
            ->selectRaw(
                'COUNT(*) as total,
                 COALESCE(SUM(budget), 0) as total_budget,
                 SUM(CASE WHEN budget IS NOT NULL THEN 1 ELSE 0 END) as with_budget,
                 SUM(CASE WHEN budget IS NULL THEN 1 ELSE 0 END) as without_budget'
            )
            ->first();

        $categorySummary = TextSearch::counts(VillageActivity::query(), 'category', true);
        $statusSummary = TextSearch::counts(VillageActivity::query(), 'status', true);

        $activityYear = DatabaseExpressions::activityYear();
        $budgetYearSummary = VillageActivity::query()
            ->selectRaw("{$activityYear} as year, COALESCE(SUM(budget), 0) as total_budget")
            ->whereNotNull('activity_date')
            ->groupByRaw($activityYear)
            ->orderByRaw($activityYear)
            ->get();

        return view('public.information.activities', [
            'activities' => $activities,
            'summary' => [
                'total' => (int) ($summary?->total ?? 0),
                'total_budget' => (float) ($summary?->total_budget ?? 0),
                'with_budget' => (int) ($summary?->with_budget ?? 0),
                'without_budget' => (int) ($summary?->without_budget ?? 0),
            ],
            'categoryChart' => [
                'labels' => $categorySummary->pluck('category')->values(),
                'data' => $categorySummary->pluck('total')->values(),
            ],
            'statusChart' => [
                'labels' => $statusSummary->pluck('status')->values(),
                'data' => $statusSummary->pluck('total')->values(),
            ],
            'budgetYearChart' => [
                'labels' => $budgetYearSummary->pluck('year')->values(),
                'data' => $budgetYearSummary->pluck('total_budget')->values(),
            ],
        ]);
    }

    public function newsIndex()
    {
        return view('public.news.index', [
            'news' => News::published()
                ->latest('published_at')
                ->paginate(9)
                ->withQueryString(),
        ]);
    }

    public function newsShow(News $news)
    {
        if (! $news->is_published) {
            abort(404);
        }

        return view('public.news.show', [
            'news' => $news,
        ]);
    }

    public function galleryIndex()
    {
        return view('public.gallery.index', [
            'galleries' => Gallery::latestNullable()
                ->paginate(12)
                ->withQueryString(),
        ]);
    }

    public function announcementIndex()
    {
        return view('public.announcements.index', [
            'announcements' => Announcement::active()
                ->latestNullable()
                ->paginate(10)
                ->withQueryString(),
        ]);
    }

    public function announcementShow(Announcement $announcement)
    {
        $isActive = Announcement::query()
            ->active()
            ->whereKey($announcement->id)
            ->exists();

        if (! $isActive) {
            abort(404);
        }

        return view('public.announcements.show', [
            'announcement' => $announcement,
        ]);
    }


    public function downloadApp()
    {
        return view('public.download-app');
    }

}
