<?php

namespace Tests\Feature\Security\Upload;

use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\Invoice;
use App\Support\TenantContext;
use App\Support\Uploads\FileCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

/*
| SB-09 (docs/rules.md, decision 161): an attachment is a PDF, JPEG or PNG by its content, 5 MB at most, ten on a document,
| on the private disk with no route to its path, and served to its own company only, one answer for what is another
| company's and what does not exist. The race for the tenth place is AttachmentRaceTest's; the logo has LogoTest.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('private');
    Storage::fake('public');
});

afterEach(fn () => app(TenantContext::class)->clear());

const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

/**
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function call(User $user, string $method, string $uri, array $data = []): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->json($method, "/api/v1/attachments{$uri}", $data);
}

/** @return TestResponse<Response> */
function upload(User $user, int $invoice, string $name, string $content, string $type = 'invoices'): TestResponse
{
    return call($user, 'POST', '', ['attachable_type' => $type, 'attachable_id' => $invoice,
        'file' => UploadedFile::fake()->createWithContent($name, $content)]);
}

function invoiceOf(User $owner): int
{
    return app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Invoice::factory()->create()->id);
}

it('SB-09 refuses wrong files and serves only to the company', function () {
    $companies = TwoCompanies::make();
    [$a, $b] = [$companies->a, $companies->b];
    $invoice = invoiceOf($a);

    $refused = [
        'a PHP file renamed .pdf' => ['invoice.pdf', "<?php system(\$_GET['c']);\n"],
        'a 6 MB PDF' => ['invoice.pdf', str_replace("endobj\n", 'endobj '.str_repeat(' ', 6 * 1024 * 1024)."\n", PDF)],
        'an HTML page renamed .png' => ['scan.png', '<html><script>alert(1)</script></html>'],
        'an SVG' => ['scan.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
        'a GIF' => ['scan.png', "GIF89a\x01\x00\x01\x00\x00\x00\x00;"],
        'an empty file' => ['invoice.pdf', ''],
        // Polyglots: libmagic calls the first two application/pdf and the next image/jpeg.
        'a page with a PDF inside' => ['invoice.pdf', "<html><script>alert(1)</script>\n".PDF],
        'a script behind the PDF signature' => ['invoice.pdf', "%PDF-1.4\n<?php system(\$_GET['c']);\n"],
        'a script behind the JPEG signature' => ['scan.jpg', "\xFF\xD8\xFF<?php system(\$_GET['c']);\n"],
        'a script behind the PNG signature' => ['scan.png', "\x89PNG\r\n\x1a\n<?php system(\$_GET['c']);\n"],
        'a PDF with an archive behind it' => ['invoice.pdf', PDF."PK\x03\x04".str_repeat("\x01", 2048)],
    ];
    foreach ($refused as $case => [$name, $content]) {
        $answer = upload($a, $invoice, $name, $content);
        expect([$answer->status(), $answer->json('code'), $answer->json('errors')])
            ->toBe([422, 'file_invalid', ['file' => [__('errors.file_invalid', [], 'ar')]]], $case);
    }
    // No file, or a text in its place.
    foreach ([[], ['file' => 'invoice.pdf'], ['file' => ['x']]] as $file) {
        call($a, 'POST', '', ['attachable_type' => 'invoices', 'attachable_id' => $invoice, ...$file])->assertStatus(422)->assertJsonPath('code', 'file_invalid');
    }
    expect(DB::table('attachments')->count())->toBe(0)->and(Storage::disk('private')->allFiles())->toBe([]);

    // The type and the stored extension are the content's, whatever the name says; 5 MB exactly passes.
    $full = str_replace("endobj\n", 'endobj '.str_repeat(' ', 5 * 1024 * 1024 - strlen(PDF) - 1)."\n", PDF);
    expect(strlen($full))->toBe(5 * 1024 * 1024);
    foreach ([['a.php', PDF, 'application/pdf', 'pdf'], ['b.pdf', (string) base64_decode(PNG), 'image/png', 'png'],
        ['c.html', (string) base64_decode(JPEG), 'image/jpeg', 'jpg'], ['d.pdf', $full, 'application/pdf', 'pdf']] as [$name, $content, $type, $extension]) {
        upload($a, $invoice, $name, $content)->assertCreated()->assertJsonPath('data.mime_type', $type)->assertJsonPath('data.size', strlen($content));
        expect((string) DB::table('attachments')->orderByDesc('id')->value('path'))->toMatch("#^tenants/{$a->tenant_id}/attachments/[A-Za-z0-9]{40}\\.{$extension}$#");
    }

    // The 11th file of a document is refused; another document has its own ten.
    for ($i = 5; $i <= 10; $i++) {
        upload($a, $invoice, "{$i}.pdf", PDF)->assertCreated();
    }
    upload($a, $invoice, '11.pdf', PDF)->assertStatus(422)->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.file.0', 'على هذا المستند 10 ملفات، وهي الحد الأقصى');
    expect(DB::table('attachments')->count())->toBe(10)->and(Storage::disk('private')->allFiles())->toHaveCount(10);
    upload($a, invoiceOf($a), '1.pdf', PDF)->assertCreated();

    // Company A's file to company B, and by its storage path: neither exists.
    $file = DB::table('attachments')->orderBy('id')->get(['id', 'path'])->firstOrFail();
    $stored = Storage::disk('private')->allFiles();
    call($b, 'GET', "/{$file->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
    call($b, 'DELETE', "/{$file->id}")->assertNotFound();
    // MySQL reads '5abc' as 5: an id is digits alone.
    call($a, 'GET', "/{$file->id}abc")->assertNotFound();
    call($a, 'DELETE', "/{$file->id}abc")->assertNotFound();
    foreach (["/storage/{$file->path}", "/{$file->path}", "/storage/app/private/{$file->path}", "/api/v1/attachments/{$file->path}"] as $url) {
        Auth::forgetGuards();
        actingAs($a, 'web')->get($url)->assertNotFound();
    }
    expect(collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->filter(fn (string $uri) => str_contains($uri, 'storage'))->all())->toBe([])
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(Storage::disk('private')->allFiles())->toBe($stored);
    call($a, 'GET', "/{$file->id}")->assertOk();
});

it('SB-09 a small file that unpacks to a huge one is refused unread, by the logo too', function () {
    // getimagesize unpacks a compressed Flash file whole: 100 MB in 100 KB would empty a worker's memory.
    $flash = "CWS\x08".pack('V', 100 * 1024 * 1024).gzcompress(str_repeat("\0", 100 * 1024 * 1024));
    $file = UploadedFile::fake()->createWithContent('scan.png', $flash);
    unset($flash);

    foreach ([FileCheck::ATTACHMENTS, FileCheck::IMAGES] as $types) {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        expect(FileCheck::extension($file, $types))->toBeNull()->and(memory_get_peak_usage() - $before)->toBeLessThan(8 * 1024 * 1024);
    }
});

it('SB-09 answers another company\'s document and file as ones that do not exist', function () {
    $companies = TwoCompanies::make();
    [$a, $b] = [$companies->a, $companies->b];
    $theirs = invoiceOf($a);
    $id = upload($a, $theirs, '1.pdf', PDF)->assertCreated()->json('data.id');
    $before = $companies->rowsOfA();
    $ask = fn (int $invoice, int $file): array => array_map(fn (TestResponse $r) => [$r->status(), $r->json()], [
        call($b, 'GET', '', ['filter' => ['attachable_type' => 'invoices', 'attachable_id' => $invoice]]),
        upload($b, $invoice, '1.pdf', PDF),
        upload($b, $invoice, '1.pdf', '<?php'),
        call($b, 'GET', "/{$file}"),
        call($b, 'DELETE', "/{$file}"),
    ]);

    expect($ask($theirs, $id))->toBe($ask(999_999, 999_999))
        ->and(array_column($ask($theirs, $id), 0))->toBe([404, 404, 422, 404, 404])
        ->and($companies->rowsOfA())->toBe($before)
        // What B sent was not kept either.
        ->and(Storage::disk('private')->allFiles())->toHaveCount(1);
});

it('SB-09 a type outside config/attachables.php is refused the same, whatever it names', function () {
    $owner = TwoCompanies::make()->a;
    $invoice = invoiceOf($owner);

    // A real table, a model's class, a key of the config, one of PK-08 and nothing at all: one answer, and no word of which exists.
    $answers = [];
    foreach (['users', User::class, 'invoices.model', 'Invoices', 'vouchers', 'nothing', '', null, ['invoices'], 1] as $type) {
        $sent = ['attachable_type' => $type, 'attachable_id' => $invoice];
        $list = call($owner, 'GET', '', ['filter' => $sent])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        $post = call($owner, 'POST', '', [...$sent, 'file' => UploadedFile::fake()->createWithContent('1.pdf', PDF)])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        expect(array_keys($list->json('errors')))->toBe(['filter.attachable_type'])->and(array_keys($post->json('errors')))->toBe(['attachable_type']);
        if (is_string($type) && $type !== '') {
            $answers[] = $post->json('errors.attachable_type');
        }
    }
    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1)->and(DB::table('attachments')->count())->toBe(0);

    // The document's id is a number, and both are asked for.
    foreach (['x', -1, null, ['1']] as $id) {
        call($owner, 'GET', '', ['filter' => ['attachable_type' => 'invoices', 'attachable_id' => $id]])->assertStatus(422)->assertJsonValidationErrors(['filter.attachable_id']);
    }
    call($owner, 'GET', '')->assertStatus(422);
    call($owner, 'GET', '', ['filter' => 'invoices'])->assertStatus(422);

    // A row of a type taken off the list later is served and deleted for nobody.
    $id = upload($owner, $invoice, '1.pdf', PDF)->json('data.id');
    config(['attachables' => array_diff_key((array) config('attachables'), ['invoices' => true])]);
    call($owner, 'GET', "/{$id}")->assertForbidden();
    call($owner, 'DELETE', "/{$id}")->assertForbidden();
});

it('SB-09 the platform owner, who has no company, reads and writes no attachment', function () {
    $owner = TwoCompanies::make()->a;
    $id = upload($owner, invoiceOf($owner), '1.pdf', PDF)->json('data.id');
    $platform = User::forSignIn()->findOrFail(DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true,
        'name' => 'Owner', 'email' => 'owner@platform.test', 'password' => bcrypt('password'), 'created_at' => now(), 'updated_at' => now()]));

    call($platform, 'GET', "/{$id}")->assertForbidden();
    call($platform, 'DELETE', "/{$id}")->assertForbidden();
    call($platform, 'GET', '', ['filter' => ['attachable_type' => 'invoices', 'attachable_id' => 1]])->assertForbidden();
    upload($platform, 1, '1.pdf', PDF)->assertForbidden();
    expect(DB::table('attachments')->count())->toBe(1);
});

it('SB-05 limits uploads to 30 a minute per user', function () {
    travelTo('2026-03-15 10:00:00'); // the clock stands still, so a slow run never opens a new minute
    $owner = TwoCompanies::make()->a;
    $other = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::factory()->role('accountant')->create());
    $invoice = invoiceOf($owner);

    // A refused file is work too, so it counts.
    for ($i = 0; $i < 30; $i++) {
        $i < 5 ? upload($owner, $invoice, '1.pdf', PDF)->assertCreated() : upload($owner, $invoice, '1.pdf', '<?php')->assertStatus(422);
    }
    expect((int) upload($owner, $invoice, '1.pdf', PDF)->assertStatus(429)->assertJsonPath('code', 'too_many_attempts')->headers->get('Retry-After'))->toBeGreaterThan(0);
    // The rest of the panel and another user go on.
    call($owner, 'GET', '', ['filter' => ['attachable_type' => 'invoices', 'attachable_id' => $invoice]])->assertOk()->assertJsonCount(5, 'data');
    upload($other, $invoice, '1.pdf', PDF)->assertCreated();

    travel(61)->seconds();
    upload($owner, $invoice, '1.pdf', PDF)->assertCreated();
    expect(DB::table('attachments')->count())->toBe(7);
});
