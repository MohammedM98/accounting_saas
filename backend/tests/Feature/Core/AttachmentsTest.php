<?php

namespace Tests\Feature\Core\Attachments;

use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Core\Models\Attachment;
use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\User;
use App\Modules\Core\Queries\AuditLogQuery;
use App\Modules\Core\Services\AttachmentService;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\Partner;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Books;
use Tests\Support\Locks;
use Throwable;

use function Pest\Laravel\actingAs;

/*
| The attachments of S3-06 (docs/packages/PK-07.md section 1, PK-07-P3-07; decisions 104 and 161): files of an invoice, a
| return or a journal entry, added to a draft and to a booked document, deleted from a draft only, listed and downloaded on
| the document's own abilities. What a file must be, the limits and other companies are UploadTest's (SB-09); two requests
| at once are AttachmentRaceTest's.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Storage::fake('private');
    Books::company();
});

afterEach(fn () => app(TenantContext::class)->clear());

const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

function member(string $role): User
{
    return $role === 'owner' ? User::query()->where('email', 'owner@amal.test')->firstOrFail()
        : User::query()->where('email', "{$role}@amal.test")->first() ?? User::factory()->role($role)->create(['email' => "{$role}@amal.test"]);
}

/**
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function ask(string $method, string $uri, array $data = [], string $role = 'owner'): TestResponse
{
    Auth::forgetGuards();

    return actingAs(member($role), 'web')->json($method, "/api/v1/attachments{$uri}", $data);
}

/** @return TestResponse<Response> */
function attach(Model $document, string $name = 'عقد.pdf', string $role = 'owner'): TestResponse
{
    return ask('POST', '', ['attachable_type' => $document->getTable(), 'attachable_id' => $document->getKey(),
        'file' => UploadedFile::fake()->createWithContent($name, PDF)], $role);
}

/** @return TestResponse<Response> */
function listed(Model $document, string $role = 'owner'): TestResponse
{
    return ask('GET', '', ['filter' => ['attachable_type' => $document->getTable(), 'attachable_id' => $document->getKey()]], $role);
}

function draftInvoice(): Invoice
{
    return Books::invoice('sales', Partner::factory()->customer()->create(), [Books::item('4101', '100.00')]);
}

function draftEntry(): JournalEntry
{
    return Books::draft([Books::line('5101', '50.00'), Books::line('1101', '0', '50.00')]);
}

/** @return list<string> every file on the private disk */
function files(): array
{
    return array_values(Storage::disk('private')->allFiles());
}

it('attaches to an approved invoice and a posted entry', function () {
    $invoice = Books::invoices()->approve(draftInvoice());
    $return = Books::returnOf($invoice, [1 => '1']);
    // Money goes in before it comes out: the cash box pays 50.00 of 200.00.
    Books::posting()->post(Books::draft([Books::line('1101', '200.00'), Books::line('3101', '0', '200.00')]));
    $entry = Books::posting()->post(draftEntry());
    $books = fn (): array => [DB::table('journal_entries')->orderBy('id')->get()->all(), DB::table('journal_lines')->orderBy('id')->get()->all(),
        DB::table('invoices')->orderBy('id')->get()->all(), DB::table('document_sequences')->orderBy('id')->get()->all()];
    $before = $books();

    foreach ([$invoice, $return, $entry] as $document) {
        $answer = attach($document)->assertCreated()->assertJsonPath('data.original_name', 'عقد.pdf')
            ->assertJsonPath('data.mime_type', 'application/pdf')->assertJsonPath('data.size', strlen(PDF))
            ->assertJsonPath('data.uploaded_by', ['id' => member('owner')->id, 'name' => 'سامي']);
        listed($document)->assertOk()->assertExactJson(['data' => [$answer->json('data')]]);

        $row = Attachment::query()->whereKey($answer->json('data.id'))->sole();
        expect([$row->attachable_type, $row->attachable_id])->toBe([$document->getTable(), $document->getKey()])
            ->and($row->path)->toMatch('#^tenants/'.app(TenantContext::class)->id().'/attachments/[A-Za-z0-9]{40}\.pdf$#')
            ->and(Storage::disk('private')->get($row->path))->toBe(PDF);
        // Audited under the file's name in S1-13.
        expect(AuditLog::query()->where('auditable_type', 'attachments')->where('auditable_id', $row->id)->pluck('event')->all())->toBe(['created']);
    }

    // A file adds evidence: nothing of the books moves.
    expect($books())->toEqual($before)
        ->and(AuditLogQuery::LABELS['attachments'])->toBe([Attachment::class, ['original_name']]);
});

it('deletes only from a draft', function () {
    foreach ([[draftInvoice(), 'document_not_draft'], [Books::draft([Books::line('1101', '200.00'), Books::line('3101', '0', '200.00')]), 'entry_not_draft']] as [$draft, $code]) {
        $gone = attach($draft, 'خطأ.pdf')->json('data.id');
        $kept = attach($draft, 'عقد.pdf')->json('data.id');
        ask('DELETE', "/{$gone}")->assertOk()->assertExactJson(['data' => ['deleted' => true]]);
        ask('DELETE', "/{$gone}")->assertNotFound();
        $path = Attachment::query()->whereKey($kept)->sole()->path;
        expect(listed($draft)->json('data.*.id'))->toBe([$kept])
            ->and(AuditLog::query()->where('auditable_type', 'attachments')->where('auditable_id', $gone)->pluck('event')->all())->toBe(['created', 'deleted']);

        // Booked, its evidence stays, whoever asks (R-12).
        $booked = $draft instanceof Invoice ? Books::invoices()->approve($draft) : Books::posting()->post($draft);
        $refused = ask('DELETE', "/{$kept}")->assertStatus(409)->assertJsonPath('code', $code);
        expect($refused->json('message'))->toBe(__("errors.{$code}", [], 'ar'));
        // A reversed entry is still a booked one.
        if ($booked instanceof JournalEntry) {
            Books::posting()->reverse($booked, '2026-03-11', 'عكس');
            ask('DELETE', "/{$kept}")->assertStatus(409)->assertJsonPath('code', $code);
        }
        expect(Attachment::query()->whereKey($kept)->exists())->toBeTrue()->and(Storage::disk('private')->exists($path))->toBeTrue();
    }
    expect(files())->toHaveCount(2);
});

it('deleting a draft invoice or entry removes its files after the commit', function () {
    $other = draftInvoice();
    attach($other);
    $kept = files();
    foreach ([[draftInvoice(), fn (Invoice $d) => Books::invoices()->deleteDraft($d)], [draftEntry(), fn (JournalEntry $d) => Books::posting()->deleteDraft($d)]] as [$draft, $delete]) {
        $ids = [attach($draft)->json('data.id'), attach($draft, 'فاتورة.pdf')->json('data.id')];
        $mine = array_values(array_diff(files(), $kept));
        expect($mine)->toHaveCount(2);

        DB::transaction(function () use ($draft, $delete, $mine, $ids) {
            $delete($draft);
            // The rows are gone with the draft, the files wait for the commit.
            expect(Attachment::query()->whereKey($ids)->exists())->toBeFalse()->and(array_diff($mine, files()))->toBe([]);
        });

        expect(files())->toBe($kept)->and($draft->newQuery()->whereKey($draft->getKey())->exists())->toBeFalse()
            // Each file's row leaves its own audit row, as the draft's lines do (R-11).
            ->and(AuditLog::query()->where('auditable_type', 'attachments')->whereIn('auditable_id', $ids)->where('event', 'deleted')->count())->toBe(2);
    }
    expect(Attachment::query()->count())->toBe(1);
});

it('a delete rolled back keeps the files', function () {
    $invoice = draftInvoice();
    $entry = draftEntry();
    $one = Attachment::query()->whereKey(attach($invoice)->json('data.id'))->sole();
    attach($entry);
    $before = files();

    foreach ([fn () => Books::invoices()->deleteDraft($invoice), fn () => Books::posting()->deleteDraft($entry),
        fn () => app(AttachmentService::class)->delete($one)] as $delete) {
        expect(fn () => DB::transaction(function () use ($delete) {
            $delete();
            throw new RuntimeException('rolled back');
        }))->toThrow(RuntimeException::class, 'rolled back');
        // A later commit does not run what the rollback dropped.
        DB::transaction(fn () => attach($invoice->refresh(), 'لاحق.pdf'));
        expect(array_diff($before, files()))->toBe([])->and(Attachment::query()->whereKey($one->id)->exists())->toBeTrue();
    }
    expect([Invoice::count(), JournalEntry::count(), JournalLine::count()])->toBe([1, 1, 2]);
});

it('an upload whose row is not saved leaves no file', function () {
    $draft = draftInvoice();
    Event::listen('eloquent.created: '.Attachment::class, fn () => throw new RuntimeException('the row is lost'));

    attach($draft)->assertStatus(500);
    expect(files())->toBe([])->and(Attachment::query()->count())->toBe(0);
});

it('an upload that the disk does not take leaves no row', function () {
    $draft = draftInvoice();
    // A file where the company's folder should be: the disk cannot write under it.
    Storage::disk('private')->put('tenants', 'x');

    attach($draft)->assertStatus(500);
    expect(Attachment::query()->count())->toBe(0)->and(files())->toBe(['tenants']);
});

it('a file the disk took in part is removed', function () {
    $draft = draftInvoice();
    // A full disk: the write fails after its first bytes are down.
    $disk = Storage::disk('private');
    Storage::set('private', Mockery::mock($disk, function (MockInterface $mock) use ($disk) {
        $mock->shouldReceive('putFileAs')->once()->andReturnUsing(function (string $folder, mixed $file, string $name) use ($disk): bool {
            $disk->put("{$folder}/{$name}", 'the first bytes');

            return false;
        });
        $mock->shouldReceive('delete')->andReturnUsing(fn (string $path) => $disk->delete($path));
    }));

    attach($draft)->assertStatus(500);
    expect($disk->allFiles())->toBe([])->and(Attachment::query()->count())->toBe(0);
});

it('an upload whose connection is lost keeps its file, since its row may be saved', function () {
    $draft = draftInvoice();
    Event::listen('eloquent.created: '.Attachment::class, fn () => throw new RuntimeException('MySQL server has gone away'));

    attach($draft)->assertStatus(500);
    expect(files())->toHaveCount(1);
});

it('the log never holds the path, and tells of a file the disk kept or lost', function () {
    $draft = draftInvoice();
    $id = attach($draft)->assertCreated()->json('data.id');
    $row = Attachment::query()->sole();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
        $logged[] = $log->message.' '.json_encode($log->context['attachment'] ?? null).(($log->context['exception'] ?? null) instanceof Throwable ? $log->context['exception'] : '');
    });

    // The insert refused by MySQL: its message holds every value of the row.
    Event::listen('eloquent.creating: '.Attachment::class, fn (Attachment $new) => $new->setAttribute('uploaded_by', 999_999));
    // The user's file name is one of them, and is no lost connection: no file stays.
    attach($draft, 'Broken pipe.pdf')->assertStatus(500);
    expect($logged)->toHaveCount(1)->and($logged[0])->toContain('23000')->and(files())->toBe([$row->path]);

    // The file lost from the disk, then one the disk does not let go (a folder in its place).
    Storage::disk('private')->delete($row->path);
    ask('GET', "/{$id}")->assertNotFound();
    Storage::disk('private')->put("{$row->path}/x", 'x');
    ask('DELETE', "/{$id}")->assertOk();
    expect($logged)->toHaveCount(3)->and($logged[1])->toContain("{$id}")->and($logged[2])->toContain("{$id}")
        ->and(implode($logged))->not->toContain("tenants/{$row->tenant_id}/")->and(implode($logged))->not->toContain('عقد')->and(implode($logged))->not->toContain('Broken pipe');
});

it('an upload and a delete lock the document alone, before they read its files', function () {
    $draft = draftInvoice();
    $service = app(AttachmentService::class);
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    $locks = Locks::during(fn () => $service->store($draft, UploadedFile::fake()->createWithContent('عقد.pdf', PDF)));
    // The count is a plain read after the lock: a gap lock on the new files would deadlock two documents' uploads.
    expect($locks)->toHaveCount(1)->and($locks[0] ?? '')->toContain('from `invoices`')->toEndWith('for update')
        ->and($queries[0])->toBe($locks[0] ?? null)->and($queries[1])->toContain('count(*)')->toContain('from `attachments`');

    $attachment = Attachment::query()->sole();
    $before = count($queries);
    $locks = Locks::during(fn () => $service->delete($attachment));
    expect($locks)->toHaveCount(1)->and($locks[0] ?? '')->toContain('from `invoices`')->toEndWith('for update')->and($queries[$before] ?? '')->toBe($locks[0] ?? null);
});

it('the list asks the document\'s view ability', function () {
    $invoice = draftInvoice();
    $entry = draftEntry();
    $ofInvoice = attach($invoice)->json('data.id');
    $ofEntry = attach($entry)->json('data.id');

    // C5: data entry reads and writes invoices and no journal entry; the viewer reads both and writes neither.
    listed($invoice, 'data_entry')->assertOk()->assertJsonCount(1, 'data');
    ask('GET', "/{$ofInvoice}", role: 'data_entry')->assertOk();
    foreach ([$entry->id, 999_999] as $id) { // whether the entry exists or not, the answer is the same
        ask('GET', '', ['filter' => ['attachable_type' => 'journal_entries', 'attachable_id' => $id]], 'data_entry')
            ->assertForbidden()->assertJsonPath('code', 'forbidden');
        ask('POST', '', ['attachable_type' => 'journal_entries', 'attachable_id' => $id, 'file' => UploadedFile::fake()->createWithContent('a.pdf', PDF)], 'data_entry')
            ->assertForbidden();
    }
    ask('GET', "/{$ofEntry}", role: 'data_entry')->assertForbidden();
    ask('DELETE', "/{$ofEntry}", role: 'data_entry')->assertForbidden();

    foreach ([[$invoice, $ofInvoice], [$entry, $ofEntry]] as [$document, $id]) {
        listed($document, 'viewer')->assertOk()->assertJsonCount(1, 'data');
        ask('GET', "/{$id}", role: 'viewer')->assertOk();
        attach($document, role: 'viewer')->assertForbidden();
        ask('DELETE', "/{$id}", role: 'viewer')->assertForbidden();
        attach($document, role: 'accountant')->assertCreated();
    }
    attach($invoice, role: 'data_entry')->assertCreated();
    ask('DELETE', "/{$ofInvoice}", role: 'data_entry')->assertOk();
    expect(Attachment::query()->count())->toBe(4);
});

it('the response never holds the path', function () {
    $draft = draftInvoice();
    $created = attach($draft)->assertCreated();
    $row = Attachment::query()->sole();
    $keys = ['id', 'original_name', 'mime_type', 'size', 'uploaded_by', 'created_at'];
    expect(array_keys($created->json('data')))->toBe($keys)->and(array_keys(listed($draft)->json('data.0')))->toBe($keys);

    $download = ask('GET', "/{$row->id}")->assertOk();
    Auth::forgetGuards();
    $log = actingAs(member('owner'), 'web')->json('GET', '/api/v1/audit-logs', ['filter' => ['date_from' => now('Asia/Hebron')->toDateString(),
        'date_to' => now('Asia/Hebron')->toDateString(), 'auditable_type' => 'attachments']])->assertOk()->assertJsonPath('data.0.label', 'عقد.pdf');
    // The file lost from the disk answers 404, without saying where it lay.
    Storage::disk('private')->delete($row->path);
    $lost = ask('GET', "/{$row->id}")->assertNotFound()->assertJsonPath('code', 'not_found');

    $random = pathinfo($row->path, PATHINFO_FILENAME);
    foreach ([$created->getContent(), (string) $download->headers, $log->getContent(), $lost->getContent(), ask('DELETE', "/{$row->id}")->getContent(),
        json_encode(AuditLog::query()->where('auditable_type', 'attachments')->get())] as $answer) {
        expect($answer)->not->toContain($random)->and($answer)->not->toContain('tenants/')->and($answer)->not->toContain('tenants\\/');
    }
});

it('takes no field of the row from the request', function () {
    $draft = draftInvoice();
    $other = User::factory()->create();
    $id = ask('POST', '', ['attachable_type' => 'invoices', 'attachable_id' => $draft->id, 'file' => UploadedFile::fake()->createWithContent('عقد.pdf', PDF),
        'id' => 999_999, 'tenant_id' => 999_999, 'disk' => 'public', 'path' => '../../.env', 'original_name' => 'x', 'mime_type' => 'text/html',
        'size' => 1, 'uploaded_by' => $other->id])->assertCreated()->json('data.id');

    $row = Attachment::query()->sole();
    expect($row->id)->toBe($id)->toBeLessThan(999_999)
        ->and($row->only(['tenant_id', 'disk', 'original_name', 'mime_type', 'size', 'uploaded_by']))->toBe(['tenant_id' => app(TenantContext::class)->id(),
            'disk' => 'private', 'original_name' => 'عقد.pdf', 'mime_type' => 'application/pdf', 'size' => strlen(PDF), 'uploaded_by' => member('owner')->id])
        ->and($row->path)->toStartWith('tenants/'.$row->tenant_id.'/attachments/');
});

it('the original name is cleaned of its path and direction characters', function () {
    $draft = draftInvoice();
    $names = [
        // a path of either kind
        ['../../etc/عقد.pdf', 'عقد.pdf'],
        ['C:\\scans\\عقد 3.pdf', 'عقد 3.pdf'],
        // Cf: U+202E shows «gpj.exe» backwards; U+200F, U+2066 and the byte-order mark; Cc: a new line, a C1 control, a NUL; Zl and Zp
        ["عقد\u{202E}gpj.exe", 'عقدgpj.exe'],
        ["\u{FEFF}\u{200F}فا\u{2066}تورة\u{2069}.pdf", 'فاتورة.pdf'],
        ["a\r\nSet-Cookie: x=1\u{0085}\0.pdf", 'aSet-Cookie: x=1.pdf'],
        ["سطر\u{2028}آخر\u{2029}.pdf", 'سطرآخر.pdf'],
        ['  عقد.pdf  ', 'عقد.pdf'],
        // at most 255 characters, not bytes
        [str_repeat('ع', 300).'.pdf', str_repeat('ع', 255)],
        // bytes that are no UTF-8
        ["scan\xFF\xC3.pdf", 'scan??.pdf'],
        // nothing left, or nothing to see
        ["\u{202E}\u{200B}", 'مرفق.pdf'],
        ["\u{00A0} \u{2003}", 'مرفق.pdf'],
        ['..', 'مرفق.pdf'],
        ['عقد/', 'مرفق.pdf'],
    ];
    foreach ($names as [$sent, $kept]) {
        $file = tempnam(sys_get_temp_dir(), 'pk07');
        file_put_contents((string) $file, PDF);
        $row = app(AttachmentService::class)->store($draft, new UploadedFile((string) $file, $sent, null, null, true));
        expect($row->refresh()->original_name)->toBe($kept, bin2hex($sent));
        app(AttachmentService::class)->delete($row);
        unlink((string) $file);
    }
    // The same through the route.
    attach($draft, "\u{202E}fdp.عقد")->assertCreated()->assertJsonPath('data.original_name', 'fdp.عقد');
});

it('the download is sent as an attachment, never inline', function () {
    $draft = draftInvoice();
    $id = attach($draft, 'عقد الإيجار.exe')->assertCreated()->json('data.id');

    $file = ask('GET', "/{$id}")->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Length', (string) strlen(PDF));
    expect($file->streamedContent())->toBe(PDF)
        // The name of RFC 6266 with the detected type's extension, beside a plain one for an old browser.
        ->and($file->headers->get('Content-Disposition'))->toBe("attachment; filename=attachment.pdf; filename*=utf-8''".rawurlencode('عقد الإيجار.pdf'))
        ->and($file->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    foreach (['page.html' => 'page.pdf', 'a"b;c%.pdf' => 'a"b;c%.pdf', '.htaccess' => 'مرفق.pdf', 'archive.tar.gz' => 'archive.tar.pdf',
        'رقم 5. شركة النور' => 'رقم 5. شركة النور.pdf', str_repeat('ع', 300).'.exe' => str_repeat('ع', 255).'.pdf'] as $sent => $shown) {
        $header = ask('GET', '/'.attach($invoice = draftInvoice(), $sent)->assertCreated()->json('data.id'))->assertOk()->headers->get('Content-Disposition');
        expect($header)->toBe("attachment; filename=attachment.pdf; filename*=utf-8''".rawurlencode($shown), $sent);
    }
});
