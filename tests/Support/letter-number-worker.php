<?php

use App\Models\LetterServiceRequest;
use App\Services\LetterDocumentService;
use App\Support\LetterSchema;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

try {
    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    foreach ($input['environment'] as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
    require dirname(__DIR__).'/server-bootstrap.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    Http::preventStrayRequests();
    $directory = realpath($input['directory']);
    if ($directory === false || dirname($directory) !== realpath(sys_get_temp_dir())
        || ! preg_match('/^siddes-letter-concurrency-[a-f0-9]{24}$/D', basename($directory))
        || ! in_array($input['worker'], [0, 1], true)) {
        throw new RuntimeException('Invalid concurrency fixture directory');
    }
    $session = DB::scalar(DB::getDriverName() === 'pgsql' ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()');
    touch($directory.'/ready-'.$input['worker']);
    $deadline = microtime(true) + 65;
    while (! is_file($directory.'/go')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Worker synchronization timeout');
        }
        usleep(10000);
    }
    $firstRead = true;
    DB::listen(function (QueryExecuted $query) use (&$firstRead): void {
        if ($firstRead && str_starts_with(strtolower($query->sql), 'select')
            && str_contains($query->sql, 'letter_number_counters')) {
            $firstRead = false;
            // Widen first-issue overlap without synchronizing on a held lock.
            usleep(120000);
        }
    });
    $sequences = [];
    for ($index = 0; $index < 4; $index++) {
        $number = app(LetterDocumentService::class)->issueLetterNumber(LetterSchema::TYPE_SKU, Carbon::parse('2026-12-01'));
        LetterServiceRequest::create([
            'ticket_number' => 'SYN-W'.$input['worker'].'-'.$index,
            'applicant_name' => 'Warga sintetis', 'nik' => '0000000000000001', 'phone' => '080000000000',
            'letter_type' => LetterSchema::TYPE_SKU, 'letter_code' => $number['code'],
            'letter_sequence' => $number['sequence'], 'official_number' => $number['official_number'],
            'submitted_at' => '2026-12-01 00:00:00',
        ]);
        $sequences[] = $number['sequence'];
    }
    echo json_encode(['passed' => true, 'sequences' => $sequences,
        'transaction_level' => DB::transactionLevel(), 'session_id' => $session]);
} catch (Throwable $error) {
    echo json_encode(['passed' => false, 'error_type' => $error::class, 'sqlstate' => (string) $error->getCode()]);
    exit(1);
}
