<?php

namespace Tests\Feature\Core\AttachmentRace;

use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Services\AttachmentService;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\Books;
use Tests\Support\StarterPlan;

/*
| PK-07-P3-07, SB-09 and decision 161: two uploads at once never pass ten files, an upload and the delete of its draft at
| once leave no file behind, and what a deadlock rolled back runs again with its files right. The races run real PHP
| processes (accounting:probe attach-invoice, delete-invoice) that must see committed rows, and a deadlock is retried only
| by an outermost transaction, so this file truncates instead of using RefreshDatabase's transaction, and empties the tables
| again after each test. The processes write to a storage folder of their own.
*/

uses(DatabaseTruncation::class);

const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

beforeEach(function () {
    Notification::fake();
    Storage::fake('private');
    StarterPlan::restore(); // DatabaseTruncation emptied plans too (decision 96)
    Books::company();
    foreach (['app/private', 'framework/cache/data', 'framework/views', 'logs'] as $folder) {
        File::makeDirectory(storage($folder), recursive: true);
    }
    File::put(storage('scan.pdf'), PDF);
});

afterEach(function () {
    File::deleteDirectory(storage());
    app(TenantContext::class)->clear();
    Schema::withoutForeignKeyConstraints(function () {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if ($table !== 'migrations') {
                DB::table($table)->truncate();
            }
        }
    });
    StarterPlan::restore(); // every database has the registration plan (decision 96)
});

/** The storage folder of the probes' processes, or $path in it. */
function storage(string $path = ''): string
{
    return sys_get_temp_dir().'/pk07-attachments-'.getmypid().($path === '' ? '' : "/{$path}");
}

function draft(): Invoice
{
    return Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]);
}

function store(Invoice $invoice): Attachment
{
    return app(AttachmentService::class)->store($invoice, UploadedFile::fake()->createWithContent('عقد.pdf', PDF));
}

/**
 * Runs each probe in its own process while this connection holds $invoice's row until all wait for it, then lets them go;
 * the first keeps its transaction open 300 ms more. Answers their sorted outcomes.
 *
 * @param  list<list<string>>  $probes
 * @return list<string>
 */
function race(Invoice $invoice, array $probes): array
{
    $startAt = (int) (microtime(true) * 1000) + 3000; // milliseconds
    $tenant = (string) app(TenantContext::class)->id();
    $env = ['DB_DATABASE' => DB::connection()->getDatabaseName(), 'LARAVEL_STORAGE_PATH' => storage()];
    $pool = Process::pool(function (Pool $pool) use ($probes, $tenant, $startAt, $env) {
        foreach ($probes as $probe) {
            $pool->path(base_path())->timeout(60)->env($env)->command([PHP_BINARY, 'artisan', 'accounting:probe', $probe[0], $tenant,
                ...array_slice($probe, 1), "--start-at={$startAt}", '--hold=300']);
        }
    })->start();
    try {
        DB::transaction(function () use ($invoice, $startAt) {
            DB::table('invoices')->where('id', $invoice->id)->lockForUpdate()->first(['id']);
            usleep(max(0, $startAt + 1000 - (int) (microtime(true) * 1000)) * 1000);
        });
    } finally {
        $results = $pool->wait(); // never leave a probe running into the next test
    }

    $outcomes = [];
    foreach ($results as $result) {
        expect($result->successful())->toBeTrue($result->errorOutput().$result->output());
        // "<outcome> <milliseconds>": each waited for this connection, so none ran before the other began.
        $words = explode(' ', trim($result->output()));
        expect((int) array_pop($words))->toBeGreaterThan(400);
        $outcomes[] = $words[0].($words[0] === 'refused' ? " {$words[1]}" : '');
    }
    sort($outcomes);

    return $outcomes;
}

/** @return list<string> the files the probes left */
function left(): array
{
    return array_map(fn ($file) => $file->getFilename(), array_values(File::allFiles(storage('app/private'))));
}

it('SB-09 two uploads at once never make an 11th file', function () {
    $draft = draft();
    for ($i = 0; $i < 9; $i++) {
        store($draft);
    }

    $probe = ['attach-invoice', (string) $draft->id, storage('scan.pdf')];
    expect(race($draft, [$probe, $probe]))->toBe(['attached', 'refused validation_failed'])
        ->and(Attachment::query()->count())->toBe(10)
        // The refused one left no file, the kept one its own.
        ->and(left())->toBe([basename((string) Attachment::query()->orderByDesc('id')->value('path'))])
        ->and(AuditLog::query()->where('auditable_type', 'attachments')->where('event', 'created')->count())->toBe(10);
});

it('an upload and the delete of its draft at once leave no file without a document', function () {
    $draft = draft();

    $outcomes = race($draft, [['attach-invoice', (string) $draft->id, storage('scan.pdf')], ['delete-invoice', (string) $draft->id]]);
    // Whichever came first: the file goes with the draft, or finds no draft to go on.
    expect($outcomes)->toBeIn([['attached', 'deleted'], ['deleted', 'refused not_found']])
        ->and([Invoice::count(), Attachment::query()->count()])->toBe([0, 0])
        ->and(left())->toBe([]);
});

/**
 * MySQL's message, once, when $event next fires: the attempt is rolled back and run again. Answers the attempts so far.
 *
 * @return Closure(): int
 */
function deadlockOnce(string $event): Closure
{
    $attempts = 0;
    Event::listen($event, function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    return function () use (&$attempts): int {
        return $attempts;
    };
}

it('an upload a deadlock rolled back runs again and leaves one file', function () {
    $draft = draft();
    $attempts = deadlockOnce('eloquent.created: '.Attachment::class);

    $row = store($draft);
    expect($attempts())->toBe(2)->and(Attachment::query()->pluck('id')->all())->toBe([$row->id])
        ->and(Storage::disk('private')->allFiles())->toBe([$row->path])
        ->and(AuditLog::query()->where('auditable_type', 'attachments')->count())->toBe(1);
});

it('a deleted draft\'s files stay through a deadlock and go after the attempt that commits', function () {
    $draft = draft();
    $path = store($draft)->path;
    $during = [];
    Event::listen('eloquent.deleted: '.Invoice::class, function () use (&$during, $path) {
        $during[] = Storage::disk('private')->exists($path);
    });
    $attempts = deadlockOnce('eloquent.deleted: '.Invoice::class);

    Books::invoices()->deleteDraft($draft);
    expect($attempts())->toBe(2)->and($during)->toBe([true, true])
        ->and([Invoice::count(), Attachment::query()->count()])->toBe([0, 0])
        ->and(Storage::disk('private')->allFiles())->toBe([]);

    // One that never commits keeps them: the failure is no deadlock, so nothing runs again.
    $kept = draft();
    $path = store($kept)->path;
    Event::listen('eloquent.deleted: '.Invoice::class, fn () => throw new RuntimeException('lost'));
    expect(fn () => Books::invoices()->deleteDraft($kept))->toThrow(RuntimeException::class, 'lost')
        ->and(Storage::disk('private')->allFiles())->toBe([$path])
        ->and([Invoice::count(), Attachment::query()->count()])->toBe([1, 1]);
});
