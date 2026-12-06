<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Household;
use App\Models\PopulationImportRun;
use App\Models\PopulationRecord;
use App\Services\PopulationHouseholdSyncService;
use App\Support\PopulationStatHelper;
use App\Support\TextSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;

class PopulationRecordController extends Controller
{
    public function __construct(
        private readonly PopulationHouseholdSyncService $householdSync,
    ) {
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $viewMode = in_array($request->query('view'), ['individual', 'moved', 'deceased'], true)
            ? $request->query('view') : 'kk';
        $selectedHamlet = $request->string('hamlet')->toString() ?: 'Semua';
        if ($selectedHamlet !== 'Semua' && ! in_array($selectedHamlet, PopulationRecord::HAMLETS, true)) {
            $selectedHamlet = 'Semua';
        }
        $search = trim((string) $request->query('q', ''));

        $residentStatsQuery = PopulationRecord::query()->active()->inHamlet($selectedHamlet);
        $this->applySearchFilter($residentStatsQuery, $search);

        $filteredTotal = (clone $residentStatsQuery)->count();
        $gender = TextSearch::genderExpression($residentStatsQuery->getConnection());
        $genderByHamlet = TextSearch::aggregate($residentStatsQuery, $gender, 'gender_name', ['total' => 'COUNT(*)'])
            ->pluck('total', 'gender_name');

        $householdsQuery = Household::query()
            ->withCount([
                'currentMembers as total_members' => function ($query): void {
                    $query->whereHas('resident', fn ($residentQuery) => $residentQuery->active());
                },
            ]);

        if ($selectedHamlet !== 'Semua') {
            $householdsQuery->whereTextEquals('dusun', $selectedHamlet);
        }

        if ($search !== '') {
            $digits = preg_replace('/\D+/', '', $search) ?: $search;
            $householdsQuery->where(function ($query) use ($search, $digits): void {
                $query->whereTextLike('no_kk', '%' . $digits . '%')
                    ->orWhereTextLike('nama_kepala_keluarga', '%' . $search . '%')
                    ->orWhereTextLike('dusun', '%' . $search . '%')
                    ->orWhereHas('currentMembers.resident', function ($residentQuery) use ($search, $digits): void {
                        $residentQuery->whereTextLike('nik', '%' . $digits . '%')
                            ->orWhereTextLike('nama_lengkap', '%' . $search . '%')
                            ->orWhereTextLike('full_name', '%' . $search . '%');
                    });
            });
        }

        $filteredHouseholdTotal = (clone $householdsQuery)
            ->whereHas('currentMembers.resident', fn ($query) => $query->active())->count();
        $records = null;
        $households = null;

        if ($viewMode !== 'kk') {
            $records = PopulationRecord::query()
                ->with('currentMembership.household')
                ->inHamlet($selectedHamlet);
            if ($viewMode !== 'individual') {
                $records->with(['documents' => fn ($query) => $query->select(
                    'id', 'population_record_id', 'jenis', 'status_keberadaan', 'original_name', 'size', 'created_at'
                )]);
            }
            if ($viewMode === 'moved') {
                $records->where('status_keberadaan', PopulationRecord::PRESENCE_MOVED);
            } elseif ($viewMode === 'deceased') {
                $records->where('status_keberadaan', PopulationRecord::PRESENCE_DECEASED);
            }
            $this->applySearchFilter($records, $search);
            $records = TextSearch::orderExpression($records, 'COALESCE(dusun, hamlet)');
            $records = TextSearch::orderExpression($records, 'COALESCE(nama_lengkap, full_name)')
                ->orderBy('id')
                ->paginate(40)
                ->withQueryString();
        } else {
            $households = $householdsQuery
                ->orderByNullable('updated_at', 'desc')
                ->orderBy('no_kk')
                ->paginate(30, ['*'], 'kk_page')
                ->withQueryString();
        }

        return view('dashboard.population.index', [
            'items' => $records,
            'households' => $households,
            'viewMode' => $viewMode,
            'filteredTotal' => $filteredTotal,
            'filteredHouseholdTotal' => $filteredHouseholdTotal,
            'hamlets' => PopulationRecord::HAMLETS,
            'selectedHamlet' => $selectedHamlet,
            'filters' => [
                'q' => $search,
            ],
            'genderSummary' => [
                'Laki-laki' => (int) ($genderByHamlet['Laki-laki'] ?? 0),
                'Perempuan' => (int) ($genderByHamlet['Perempuan'] ?? 0),
            ],
            'recentImports' => PopulationImportRun::query()
                ->with('user:id,name')
                ->latestNullable()
                ->limit(5)
                ->get(),
        ]);
    }

    public function statistics(Request $request): JsonResponse
    {
        $selectedHamlet = $request->string('hamlet')->toString() ?: 'Semua';
        if ($selectedHamlet !== 'Semua' && ! in_array($selectedHamlet, PopulationRecord::HAMLETS, true)) {
            $selectedHamlet = 'Semua';
        }
        $search = trim((string) $request->query('q', ''));
        $query = PopulationRecord::query()->active()->inHamlet($selectedHamlet);
        $this->applySearchFilter($query, $search);

        $hamlets = TextSearch::aggregate($query, 'COALESCE(dusun, hamlet)', 'hamlet_name', ['total' => 'COUNT(*)']);
        $gender = TextSearch::genderExpression($query->getConnection());
        $genders = TextSearch::aggregate($query, $gender, 'gender_name', ['total' => 'COUNT(*)'])
            ->pluck('total', 'gender_name');
        $ageSummary = PopulationStatHelper::formatAgeAggregation(
            (clone $query)->selectRaw(PopulationStatHelper::buildAgeSqlCases())->first(),
        );
        $educationSummary = PopulationStatHelper::buildEducationSummary(
            TextSearch::aggregate(
                $query,
                "COALESCE(NULLIF(RTRIM(pendidikan_update), ''), pendidikan)",
                'pendidikan',
                ['total' => 'COUNT(*)'],
            ),
        );

        return response()->json([
            'hamlets' => ['labels' => $hamlets->pluck('hamlet_name'), 'data' => $hamlets->pluck('total')->map(fn ($total): int => (int) $total)],
            'genders' => ['labels' => ['Laki-laki', 'Perempuan'], 'data' => [(int) ($genders['Laki-laki'] ?? 0), (int) ($genders['Perempuan'] ?? 0)]],
            'ages' => $ageSummary,
            'education' => $educationSummary,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $prefillHousehold = $request->integer('household')
            ? Household::query()->findOrFail($request->integer('household'))
            : null;
        $formMode = $prefillHousehold ? 'member' : ($request->query('mode') === 'household' ? 'household' : 'resident');
        $title = match ($formMode) {
            'household' => 'Tambah KK Baru',
            'member' => 'Tambah Anggota Keluarga',
            default => 'Tambah Penduduk',
        };

        return view('dashboard.population.form', [
            'item' => new PopulationRecord(),
            'method' => 'POST',
            'route' => route('dashboard.population-records.store'),
            'title' => $title,
            'formMode' => $formMode,
            'prefillHousehold' => $prefillHousehold,
            'hamlets' => PopulationRecord::HAMLETS,
            'statusPerkawinanOptions' => PopulationRecord::STATUS_PERKAWINAN_OPTIONS,
            'statusHubunganOptions' => PopulationRecord::STATUS_HUBUNGAN_OPTIONS,
            'golonganDarahOptions' => PopulationRecord::GOLONGAN_DARAH_OPTIONS,
            'presenceOptions' => PopulationRecord::PRESENCE_OPTIONS,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $payload = $this->validatePayload($request);

        $household = DB::transaction(function () use ($payload): Household {
            $resident = PopulationRecord::create($this->extractResidentPayload($payload));

            return $this->householdSync->sync($resident, $payload);
        }, 3);
        Cache::forget('dashboard_population_summary');

        if ($request->filled('context_household_id')) {
            return redirect()
                ->route('dashboard.population-households.show', $household)
                ->with('success', 'Anggota keluarga berhasil ditambahkan.');
        }

        return redirect()->route('dashboard.population-records.index')->with('success', 'Data kependudukan berhasil ditambahkan.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        abort(404);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, PopulationRecord $populationRecord)
    {
        $populationRecord->loadMissing([
            'currentMembership.household',
            'documents' => fn ($query) => $query->select(
                'id', 'population_record_id', 'jenis', 'status_keberadaan', 'original_name', 'size', 'created_at'
            ),
        ]);
        $household = $populationRecord->currentMembership?->household;

        if ($household) {
            $populationRecord->setAttribute('no_kk', $household->no_kk);
            $populationRecord->setAttribute('nama_kepala_keluarga', $household->nama_kepala_keluarga);
            $populationRecord->setAttribute('alamat', $household->alamat);
        }

        return view('dashboard.population.form', [
            'item' => $populationRecord,
            'method' => 'PUT',
            'route' => route('dashboard.population-records.update', $populationRecord),
            'title' => 'Edit Data Kependudukan',
            'formMode' => 'edit',
            'prefillHousehold' => $household,
            'contextHouseholdContext' => $request->integer('household') ?: null,
            'hamlets' => PopulationRecord::HAMLETS,
            'statusPerkawinanOptions' => PopulationRecord::STATUS_PERKAWINAN_OPTIONS,
            'statusHubunganOptions' => PopulationRecord::STATUS_HUBUNGAN_OPTIONS,
            'golonganDarahOptions' => PopulationRecord::GOLONGAN_DARAH_OPTIONS,
            'presenceOptions' => PopulationRecord::PRESENCE_OPTIONS,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, PopulationRecord $populationRecord)
    {
        $payload = $this->validatePayload($request);

        $household = DB::transaction(function () use ($populationRecord, $payload): Household {
            // A retry needs fresh model state after any earlier attempt was rolled back.
            $resident = PopulationRecord::query()->findOrFail($populationRecord->getKey());
            $resident->update($this->extractResidentPayload($payload));

            return $this->householdSync->sync($resident, $payload);
        }, 3);
        Cache::forget('dashboard_population_summary');

        if ($request->integer('context_household_id') === $household->id) {
            return redirect()
                ->route('dashboard.population-households.show', $household)
                ->with('success', 'Data penduduk berhasil diperbarui.');
        }

        return redirect()->route('dashboard.population-records.index')->with('success', 'Data kependudukan berhasil diperbarui.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, PopulationRecord $populationRecord)
    {
        if ($populationRecord->documents()->exists()) {
            return back()->with('error', 'Hapus dokumen warga terlebih dahulu sebelum menghapus data penduduk.');
        }
        $householdIds = $populationRecord->householdMemberships()->pluck('household_id')->all();
        $returnHouseholdId = $request->integer('context_household_id');
        $populationRecord->delete();
        $this->householdSync->cleanupEmptyHouseholds($householdIds);
        Cache::forget('dashboard_population_summary');

        if ($returnHouseholdId && Household::query()->whereKey($returnHouseholdId)->exists()) {
            return redirect()
                ->route('dashboard.population-households.show', $returnHouseholdId)
                ->with('success', 'Data penduduk berhasil dihapus.');
        }

        return redirect()->route('dashboard.population-records.index')->with('success', 'Data kependudukan berhasil dihapus.');
    }

    private function validatePayload(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'nama_lengkap' => ['required', 'string', 'max:255'],
            'nik' => [
                'required',
                'digits:16',
                Rule::unique('population_records', 'nik')->ignore($request->route('population_record')),
            ],
            'no_kk' => ['required', 'digits:16'],
            'nama_kepala_keluarga' => ['nullable', 'string', 'max:255'],
            'alamat' => ['nullable', 'string', 'max:2000'],
            'rt' => ['nullable', 'digits_between:1,3'],
            'rw' => ['nullable', 'digits_between:1,3'],
            'kode_pos' => ['nullable', 'digits_between:4,10'],
            'dusun' => ['required', Rule::in(PopulationRecord::HAMLETS)],
            'desa' => ['nullable', 'string', 'max:120'],
            'kecamatan' => ['nullable', 'string', 'max:120'],
            'kabupaten' => ['nullable', 'string', 'max:120'],
            'provinsi' => ['nullable', 'string', 'max:120'],
            'no_urut_kk' => ['nullable', 'integer', 'min:1', 'max:999'],
            'status_hubungan' => ['required', Rule::in(PopulationRecord::STATUS_HUBUNGAN_OPTIONS)],
            'jenis_kelamin' => ['required', Rule::in(['Laki-laki', 'Perempuan'])],
            'tempat_lahir' => ['required', 'string', 'max:255'],
            'tanggal_lahir' => ['required', 'date', 'before_or_equal:today'],
            'agama' => ['required', 'string', 'max:255'],
            'pendidikan' => ['nullable', 'string', 'max:255'],
            'pendidikan_update' => ['nullable', Rule::in(PopulationStatHelper::EDUCATION_BUCKETS)],
            'status_keberadaan' => ['required', Rule::in(PopulationRecord::PRESENCE_OPTIONS)],
            'jenis_pekerjaan' => ['required', 'string', 'max:255'],
            'status_perkawinan' => ['required', Rule::in(PopulationRecord::STATUS_PERKAWINAN_OPTIONS)],
            'kewarganegaraan' => ['required', Rule::in(['WNI', 'WNA'])],
            'no_paspor' => ['nullable', 'string', 'max:80'],
            'no_kitas_kitap' => ['nullable', 'string', 'max:80'],
            'nama_ayah' => ['nullable', 'string', 'max:255'],
            'nama_ibu' => ['nullable', 'string', 'max:255'],
            'golongan_darah' => ['nullable', Rule::in(PopulationRecord::GOLONGAN_DARAH_OPTIONS)],
            'context_household_id' => ['nullable', 'integer', 'exists:households,id'],
        ]);

        $validator->after(function ($validator) use ($request): void {
            if (($request->input('kewarganegaraan') === 'WNA')
                && ! $request->filled('no_paspor')
                && ! $request->filled('no_kitas_kitap')) {
                $validator->errors()->add('no_paspor', 'Untuk WNA, isi minimal nomor paspor atau nomor KITAS/KITAP.');
            }
        });

        $validated = $validator->validate();
        $validated += array_fill_keys([
            'nama_kepala_keluarga', 'alamat', 'rt', 'rw', 'kode_pos', 'desa',
            'kecamatan', 'kabupaten', 'provinsi', 'no_urut_kk', 'pendidikan',
            'no_paspor', 'no_kitas_kitap', 'nama_ayah', 'nama_ibu', 'golongan_darah',
        ], null);
        $validated['full_name'] = $validated['nama_lengkap'];
        $validated['birth_place'] = $validated['tempat_lahir'];
        $validated['birth_date'] = $validated['tanggal_lahir'];
        $validated['gender'] = $validated['jenis_kelamin'];
        $validated['hamlet'] = $validated['dusun'];
        $validated['religion'] = $validated['agama'];
        $validated['occupation'] = $validated['jenis_pekerjaan'];
        $validated['pekerjaan'] = $validated['jenis_pekerjaan'];
        $validated['nkk'] = $validated['no_kk'];
        $validated['desa'] = $validated['desa'] ?: PopulationRecord::DEFAULT_VILLAGE;
        $validated['kecamatan'] = $validated['kecamatan'] ?: PopulationRecord::DEFAULT_DISTRICT;
        $validated['kabupaten'] = $validated['kabupaten'] ?: PopulationRecord::DEFAULT_REGENCY;
        $validated['provinsi'] = $validated['provinsi'] ?: PopulationRecord::DEFAULT_PROVINCE;
        $validated['kode_pos'] = $validated['kode_pos'] ?: PopulationRecord::DEFAULT_POSTAL_CODE;
        $validated['rt'] = $validated['rt'] ? str_pad((string) $validated['rt'], 3, '0', STR_PAD_LEFT) : null;
        $validated['rw'] = $validated['rw'] ? str_pad((string) $validated['rw'], 3, '0', STR_PAD_LEFT) : null;
        $validated['address_detail'] = $validated['alamat'] ?: null;
        $validated['nama_kepala_keluarga'] = $validated['nama_kepala_keluarga'] ?: (
            $validated['status_hubungan'] === 'Kepala Keluarga' ? $validated['nama_lengkap'] : null
        );

        return $validated;
    }

    private function extractResidentPayload(array $payload): array
    {
        return [
            'nama_lengkap' => $payload['nama_lengkap'],
            'full_name' => $payload['full_name'],
            'nik' => $payload['nik'],
            'no_kk' => $payload['no_kk'],
            'nkk' => $payload['nkk'],
            'jenis_kelamin' => $payload['jenis_kelamin'],
            'gender' => $payload['gender'],
            'tempat_lahir' => $payload['tempat_lahir'],
            'birth_place' => $payload['birth_place'],
            'tanggal_lahir' => $payload['tanggal_lahir'],
            'birth_date' => $payload['birth_date'],
            'agama' => $payload['agama'],
            'religion' => $payload['religion'],
            'pendidikan' => $payload['pendidikan'],
            ...(array_key_exists('pendidikan_update', $payload)
                ? ['pendidikan_update' => $payload['pendidikan_update'] ?: null]
                : []),
            'status_keberadaan' => $payload['status_keberadaan'],
            'jenis_pekerjaan' => $payload['jenis_pekerjaan'],
            'pekerjaan' => $payload['pekerjaan'],
            'occupation' => $payload['occupation'],
            'status_perkawinan' => $payload['status_perkawinan'],
            'status_hubungan' => $payload['status_hubungan'],
            'kewarganegaraan' => $payload['kewarganegaraan'],
            'no_paspor' => $payload['no_paspor'] ?: null,
            'no_kitas_kitap' => $payload['no_kitas_kitap'] ?: null,
            'nama_ayah' => $payload['nama_ayah'] ?: null,
            'nama_ibu' => $payload['nama_ibu'] ?: null,
            'golongan_darah' => $payload['golongan_darah'] ?: null,
            'rt' => $payload['rt'] ?: null,
            'rw' => $payload['rw'] ?: null,
            'dusun' => $payload['dusun'],
            'hamlet' => $payload['hamlet'],
            'desa' => $payload['desa'],
            'kecamatan' => $payload['kecamatan'],
            'kabupaten' => $payload['kabupaten'],
            'provinsi' => $payload['provinsi'],
            'kode_pos' => $payload['kode_pos'],
            'address_detail' => $payload['address_detail'],
        ];
    }

    private function applySearchFilter(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $digits = preg_replace('/\D+/', '', $search) ?: $search;

        $query->where(function (Builder $builder) use ($digits, $search): void {
            $builder->whereTextLike('nik', '%' . $digits . '%')
                ->orWhereTextLike('no_kk', '%' . $digits . '%')
                ->orWhereTextLike('nkk', '%' . $digits . '%')
                ->orWhereTextLike('nama_lengkap', '%' . $search . '%')
                ->orWhereTextLike('full_name', '%' . $search . '%');
        });
    }

}
