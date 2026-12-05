<?php

namespace Tests\Integration;

use App\Models\LetterNumberCounter;
use App\Models\LetterServiceRequest;
use App\Support\LetterSchema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ServerConcurrency;
use Tests\TestCase;

class LetterNumberConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertContains(realpath(base_path('tests/server-bootstrap.php')), get_included_files());
        $this->assertContains(DB::getDriverName(), ['pgsql', 'mysql']);
        $this->assertSame(0, DB::transactionLevel());
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public static function counterScenarios(): array
    {
        return ['first issue' => [null, null, 0], 'existing counter' => [40, null, 40],
            'missing counter with history' => [null, 90, 90], 'stale counter with history' => [2, 90, 90]];
    }

    #[DataProvider('counterScenarios')]
    public function test_independent_sessions_issue_distinct_monotonic_numbers(?int $counter, ?int $history, int $start): void
    {
        if ($counter !== null) {
            LetterNumberCounter::create(['year' => 2026, 'letter_code' => 'SKU', 'last_number' => $counter]);
        }
        if ($history !== null) {
            LetterServiceRequest::create([
                'ticket_number' => 'SYN-OLD', 'applicant_name' => 'Warga sintetis lama', 'nik' => '0000000000000001',
                'phone' => '080000000000', 'letter_type' => LetterSchema::TYPE_SKU, 'letter_code' => 'SKU',
                'letter_sequence' => $history, 'official_number' => '090/SKU/LMBG/I/2026',
                'submitted_at' => '2026-01-01 00:00:00',
            ]);
        }
        $results = ServerConcurrency::run('tests/Support/letter-number-worker.php', []);
        $this->assertCount(2, array_unique(array_column($results, 'session_id')));
        foreach ($results as $result) {
            $this->assertSame(0, $result['transaction_level']);
        }
        $sequences = array_merge(...array_column($results, 'sequences'));
        sort($sequences);
        $this->assertSame(range($start + 1, $start + 8), $sequences);
        $this->assertSame($start + 8, (int) LetterNumberCounter::value('last_number'));
        $this->assertSame(1, LetterNumberCounter::count());
        $this->assertSame($history === null ? 8 : 9, LetterServiceRequest::count());
        $this->assertSame(LetterServiceRequest::count(), LetterServiceRequest::query()->distinct()->count('official_number'));
        if ($history !== null) {
            $this->assertSame('090/SKU/LMBG/I/2026', LetterServiceRequest::where('ticket_number', 'SYN-OLD')->value('official_number'));
        }
        $this->assertSame(0, DB::transactionLevel());
    }
}
