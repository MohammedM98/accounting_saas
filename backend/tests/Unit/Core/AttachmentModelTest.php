<?php

namespace Tests\Unit\Core\AttachmentModel;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Invoice;
use App\Support\MissingTenant;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

use function Pest\Laravel\get;

/*
| The attachments table of database section 3 (PK-07-P2-02): company-owned (BelongsToTenant,
| Audited), the polymorphic pair named by the documents' tables (decision 146 (1)) with its index,
| the composite key to users, and the private disk with no URL.
*/

uses(RefreshDatabase::class);

afterEach(function () {
    app(TenantContext::class)->clear();
    Auth::forgetGuards();
});

/** Runs $fn as $tenant. */
function asCompany(Tenant $tenant, callable $fn): mixed
{
    return app(TenantContext::class)->run($tenant->id, $fn);
}

it('R-08 is scoped to the company', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $theirs = asCompany($b, fn () => Attachment::factory()->create());

    asCompany($a, function () use ($a, $theirs) {
        $invoice = Invoice::factory()->create();
        $entry = JournalEntry::factory()->create();
        $user = User::factory()->create();

        // tenant_id comes from the company, never from input; uploaded_by and the path are set by the service.
        $attachment = new Attachment(['original_name' => 'فاتورة المورد.pdf', 'mime_type' => 'application/pdf', 'size' => 2048,
            'path' => 'tenants/'.$a->id.'/attachments/abc.pdf', 'tenant_id' => 999]);
        $attachment->attachable()->associate($invoice);
        $attachment->uploaded_by = $user->id;
        $attachment->save();
        $onEntry = Attachment::factory()->for($entry, 'attachable')->create();

        expect(Attachment::orderBy('id')->pluck('id')->all())->toBe([$attachment->id, $onEntry->id])
            ->and(Attachment::find($theirs->id))->toBeNull()
            ->and($attachment->tenant_id)->toBe($a->id)
            // The database's default disk, read before and after the save.
            ->and($attachment->disk)->toBe('private')
            ->and($attachment->refresh()->disk)->toBe('private')
            ->and($attachment->size)->toBe(2048)
            // The polymorphic pair is named by the document's table (decision 146 (1)).
            ->and([$attachment->attachable_type, $attachment->attachable_id])->toBe(['invoices', $invoice->id])
            ->and([$onEntry->attachable_type, $onEntry->attachable_id])->toBe(['journal_entries', $entry->id])
            ->and($invoice->is($attachment->attachable))->toBeTrue()
            ->and($entry->is($onEntry->attachable))->toBeTrue()
            ->and($user->is($attachment->uploadedBy))->toBeTrue()
            // The factory's file lies in the company's folder of the private disk with a random name.
            ->and($onEntry->path)->toStartWith('tenants/'.$a->id.'/attachments/')->toEndWith('.pdf');

        // Audited.
        $logged = AuditLog::where('auditable_type', 'attachments')->where('auditable_id', $attachment->id)->sole()->new_values;
        expect($logged)->toMatchArray(['attachable_type' => 'invoices', 'attachable_id' => $invoice->id, 'original_name' => 'فاتورة المورد.pdf', 'size' => 2048])
            // The storage path is never in a response, the audit log's included.
            ->and(array_key_exists('path', (array) $logged))->toBeFalse();
    });

    expect(fn () => Attachment::count())->toThrow(MissingTenant::class);

    expect(collect(Schema::getColumns('attachments'))->map(fn (array $c) => [$c['name'], $c['type'], $c['nullable'], $c['default']])->all())->toBe([
        ['id', 'bigint unsigned', false, null], ['tenant_id', 'bigint unsigned', false, null],
        ['attachable_type', 'varchar(50)', false, null], ['attachable_id', 'bigint unsigned', false, null],
        ['disk', 'varchar(20)', false, 'private'], ['path', 'varchar(255)', false, null],
        ['original_name', 'varchar(255)', false, null], ['mime_type', 'varchar(100)', false, null],
        ['size', 'int unsigned', false, null], ['uploaded_by', 'bigint unsigned', false, null],
        ['created_at', 'timestamp', true, null], ['updated_at', 'timestamp', true, null],
    ])->and(collect(Schema::getIndexes('attachments'))->map(fn (array $i) => [implode(',', $i['columns']), $i['unique']])->sortBy(0)->values()->all())->toBe([
        ['id', true], ['tenant_id,attachable_type,attachable_id', false], ['tenant_id,id', true], ['tenant_id,uploaded_by', false],
    ]);
});

it('an uploader of another company is refused by the composite key', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $ours = asCompany($a, fn () => User::factory()->create()->id);
    $theirs = asCompany($b, fn () => User::factory()->create()->id);
    $row = fn (int $user) => ['tenant_id' => $a->id, 'attachable_type' => 'invoices', 'attachable_id' => 1, 'path' => 'tenants/'.$a->id.'/attachments/x.pdf',
        'original_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'size' => 1, 'uploaded_by' => $user];

    expect(fn () => DB::table('attachments')->insert($row($theirs)))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(fn () => DB::table('attachments')->insert([...$row($ours), 'tenant_id' => 999_999]))->toThrow(QueryException::class, 'foreign key constraint')
        ->and(DB::table('attachments')->insertGetId($row($ours)))->toBeInt()
        // An uploader with a file cannot be deleted under it.
        ->and(fn () => DB::table('users')->where('id', $ours)->delete())->toThrow(QueryException::class, 'foreign key constraint')
        ->and(collect(Schema::getForeignKeys('attachments'))->map(fn (array $f) => [implode(',', $f['columns']), $f['foreign_table'],
            implode(',', $f['foreign_columns']), $f['on_delete'], $f['on_update']])->sortBy(0)->values()->all())->toBe([
                ['tenant_id', 'tenants', 'id', 'restrict', 'restrict'],
                ['tenant_id,uploaded_by', 'users', 'tenant_id,id', 'restrict', 'restrict'],
            ]);
});

it('the private disk has no public URL', function () {
    $disk = config('filesystems.disks.private');

    // A local disk outside public/ and storage/app/public, with no url and no signed /storage route (SB-09).
    expect($disk['driver'])->toBe('local')
        ->and($disk['root'])->toBe(storage_path('app/private'))
        ->and($disk)->not->toHaveKey('url')
        ->and($disk['serve'])->toBeFalse()
        ->and($disk['visibility'])->toBe('private');

    // A file put there has no temporary URL and no route answers its path.
    $path = 'tenants/0/attachments/'.bin2hex(random_bytes(8)).'.pdf';
    Storage::disk('private')->put($path, '%PDF-1.4');
    try {
        expect(fn () => Storage::disk('private')->temporaryUrl($path, now()->addMinute()))->toThrow(RuntimeException::class);
        get('/storage/'.$path)->assertNotFound();
    } finally {
        Storage::disk('private')->deleteDirectory('tenants/0');
    }
});
