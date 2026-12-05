<?php

namespace Tests\Feature;

use App\Models\LetterNumberCounter;
use App\Models\LetterServiceRequest;
use App\Services\LetterDocumentService;
use App\Support\LetterSchema;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class LetterNumberCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_sequences_are_shared_by_year_and_code_and_keep_the_number_format(): void
    {
        $service = app(LetterDocumentService::class);
        $first = $service->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-01-01'));
        $second = $service->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'));
        $this->assertSame(['code' => 'SKU', 'sequence' => 1, 'sequence_padded' => '001', 'official_number' => '001/SKU/LMBG/I/2026'], $first);
        $this->assertSame('002/SKU/LMBG/XII/2026', $second['official_number']);
        $this->assertSame(1, $service->issueLetterNumber(LetterSchema::TYPE_SKD, Carbon::parse('2026-01-01'))['sequence']);
        $this->assertSame(1, $service->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2027-01-01'))['sequence']);
        $this->assertSame(3, LetterNumberCounter::count());
    }

    public function test_existing_counter_never_moves_backwards_and_padding_does_not_truncate(): void
    {
        LetterNumberCounter::create(['year' => 2026, 'letter_code' => 'SKU', 'last_number' => 1234]);
        $this->historicalLetter(90, 2026);
        $number = app(LetterDocumentService::class)->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'));
        $this->assertSame(1235, $number['sequence']);
        $this->assertSame('1235/SKU/LMBG/XII/2026', $number['official_number']);
        $this->assertSame(1235, (int) LetterNumberCounter::value('last_number'));
        $this->assertSame('090/SKU/LMBG/I/2026', LetterServiceRequest::value('official_number'));
    }

    public function test_missing_counter_starts_after_historical_numbers_in_the_same_year(): void
    {
        $this->historicalLetter(90, 2026);
        $this->historicalLetter(800, 2025);
        $this->assertSame(91, app(LetterDocumentService::class)->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'))['sequence']);
    }

    public function test_stale_counter_is_reconciled_with_existing_official_numbers(): void
    {
        LetterNumberCounter::create(['year' => 2026, 'letter_code' => 'SKU', 'last_number' => 2]);
        $this->historicalLetter(90, 2026);
        $this->assertSame(91, app(LetterDocumentService::class)->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'))['sequence']);
    }

    public function test_number_reservation_participates_in_the_callers_transaction(): void
    {
        LetterNumberCounter::create(['year' => 2026, 'letter_code' => 'SKU', 'last_number' => 10]);
        try {
            DB::transaction(function (): void {
                $number = app(LetterDocumentService::class)->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'));
                $this->assertSame(11, $number['sequence']);
                throw new RuntimeException('Synthetic rollback');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic rollback', $exception->getMessage());
        }
        $this->assertSame(10, (int) LetterNumberCounter::value('last_number'));
        $this->assertSame(11, app(LetterDocumentService::class)->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'))['sequence']);
    }

    public function test_missing_counter_schema_fails_closed_instead_of_issuing_an_unsafe_number(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('letter_number_counters')->andReturnFalse();
        Schema::shouldReceive('hasTable')->with('letter_service_requests')->andReturnTrue();
        Schema::shouldReceive('hasColumn')->with('letter_service_requests', 'letter_code')->andReturnTrue();
        Schema::shouldReceive('hasColumn')->with('letter_service_requests', 'letter_sequence')->andReturnTrue();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Penomoran surat belum siap');
        app(LetterDocumentService::class)->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'));
    }

    private function historicalLetter(int $sequence, int $year): void
    {
        LetterServiceRequest::create([
            'ticket_number' => 'SYN-'.$year.'-'.$sequence, 'applicant_name' => 'Warga sintetis',
            'nik' => '0000000000000001', 'phone' => '080000000000', 'letter_type' => LetterSchema::TYPE_SKU,
            'letter_code' => 'SKU', 'letter_sequence' => $sequence,
            'official_number' => str_pad((string) $sequence, 3, '0', STR_PAD_LEFT).'/SKU/LMBG/I/'.$year,
            'submitted_at' => $year.'-01-01 00:00:00',
        ]);
    }
}
