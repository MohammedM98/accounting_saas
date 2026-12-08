<?php

namespace Tests\Feature\Core\Logo;

use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\actingAs;

/*
| The company logo of S1-12 (docs/packages/PK-03.md PK-03-P3-05; screens S1, point 19; SB-09): a PNG
| or JPEG detected from its content, at most 5 MB, stored on the private disk under the company's
| folder with a random name, and streamed by GET /api/v1/settings/logo to the signed-in users of the
| company only. There is never a public or signed URL.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    Storage::fake('public');
});
afterEach(fn () => app(TenantContext::class)->clear());

/** A 1×1 PNG and a 1×1 JPEG, real images. */
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

function company(string $email): User
{
    $owner = app(RegistrationService::class)->register(['name' => 'شركة النور للتجارة', 'legal_name' => null,
        'tax_number' => '562345678', 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'phone' => '0599123456', 'password' => 'Nour-Trade-2026!']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

function memberOf(User $owner, string $role): User
{
    return app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => User::factory()->role($role)->create(['email' => "{$role}.{$owner->tenant_id}@nour.test"]));
}

/** @return TestResponse<Response> */
function upload(User $user, string $name, string $content): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->post('/api/v1/settings/logo', ['file' => UploadedFile::fake()->createWithContent($name, $content)],
        ['Accept' => 'application/json']);
}

/** @return TestResponse<Response> */
function send(User $user, string $method, string $uri): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->json($method, $uri);
}

function logoPath(User $owner): ?string
{
    $value = DB::table('tenant_settings')->where('tenant_id', $owner->tenant_id)->where('key', 'logo_path')->value('value');

    return is_string($value) ? json_decode($value, true) : null;
}

it('stores a PNG on the private disk under the company', function () {
    $owner = company('owner@nour.test');
    $png = (string) base64_decode(PNG);

    upload($owner, 'شعار.png', $png)->assertOk()->assertExactJson(['data' => ['logo_url' => '/api/v1/settings/logo']]);

    // On the private disk, under the company's folder, with a random name of its detected type.
    $path = (string) logoPath($owner);
    expect($path)->toMatch('#^tenants/'.$owner->tenant_id.'/[A-Za-z0-9]{40}\.png$#')
        ->and(Storage::disk('local')->get($path))->toBe($png)
        ->and(config('filesystems.disks.local.url'))->toBeNull()   // no public URL
        ->and(config('filesystems.disks.local.serve'))->toBeFalse() // no signed /storage route
        ->and(Storage::disk('public')->allFiles())->toBe([]);
    expect(collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->filter(fn (string $uri) => str_contains($uri, 'storage'))->all())
        ->toBe([]);

    // Every user of the company reads it, from its own endpoint only.
    $clerk = memberOf($owner, 'data_entry');
    send($clerk, 'GET', '/api/v1/me')->assertJsonPath('data.company_header.has_logo', true);
    $file = send($clerk, 'GET', '/api/v1/settings/logo')->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($file->getContent())->toBe($png);
    // The same logo again is a 304 by its ETag, the file's random name.
    Auth::forgetGuards();
    actingAs($clerk, 'web')->get('/api/v1/settings/logo', ['If-None-Match' => (string) $file->headers->get('ETag')])->assertStatus(304);
    send($owner, 'GET', '/api/v1/settings')->assertJsonPath('data.settings.logo_url', '/api/v1/settings/logo');

    // A JPEG replaces it: the old file is removed, one audit row for the key.
    $before = (int) DB::table('audit_logs')->max('id');
    upload($owner, 'logo.jpg', (string) base64_decode(JPEG))->assertOk();
    $jpeg = (string) logoPath($owner);
    expect($jpeg)->toEndWith('.jpg')->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(DB::table('audit_logs')->where('id', '>', $before)->pluck('event')->all())->toBe(['updated']);
    send($clerk, 'GET', '/api/v1/settings/logo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    // Removed: the file goes, the key is emptied, and the logo is not found.
    send($owner, 'DELETE', '/api/v1/settings/logo')->assertOk()->assertExactJson(['data' => ['logo_url' => null]]);
    expect(logoPath($owner))->toBeNull()->and(Storage::disk('local')->allFiles())->toBe([]);
    send($clerk, 'GET', '/api/v1/settings/logo')->assertNotFound()->assertJsonPath('code', 'not_found');
    send($clerk, 'GET', '/api/v1/me')->assertJsonPath('data.company_header.has_logo', false);
    send($owner, 'DELETE', '/api/v1/settings/logo')->assertOk(); // nothing to remove
});

it('refuses 6 MB and a renamed PDF with file_invalid', function () {
    $owner = company('owner@nour.test');
    $png = (string) base64_decode(PNG);
    upload($owner, 'logo.png', $png)->assertOk();
    $kept = logoPath($owner);
    $before = (int) DB::table('audit_logs')->max('id');

    $refused = [
        'six megabytes' => ['logo.png', $png.str_repeat("\0", 6 * 1024 * 1024)],
        'a renamed PDF' => ['logo.png', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n"],
        'a renamed PHP file' => ['logo.jpg', "<?php echo 'x';\n"],
        'a GIF' => ['logo.png', "GIF89a\x01\x00\x01\x00\x00\x00\x00;"],
    ];
    foreach ($refused as $case => [$name, $content]) {
        upload($owner, $name, $content)->assertStatus(422)->assertJsonPath('code', 'file_invalid')
            ->assertJsonPath('errors.file.0', 'الملف يجب أن يكون PDF أو صورة JPEG أو PNG بحجم 5 ميغابايت أو أقل');
    }
    // No file at all, or a text field in its place.
    send($owner, 'POST', '/api/v1/settings/logo')->assertStatus(422)->assertJsonPath('code', 'file_invalid');
    Auth::forgetGuards();
    actingAs($owner, 'web')->postJson('/api/v1/settings/logo', ['file' => 'logo.png'])->assertStatus(422)->assertJsonPath('code', 'file_invalid');

    // The old logo stays, nothing else was stored and nothing was logged.
    expect(logoPath($owner))->toBe($kept)->and(Storage::disk('local')->allFiles())->toBe([$kept])
        ->and((int) DB::table('audit_logs')->max('id'))->toBe($before);

    // Exactly 5 MB is accepted.
    upload($owner, 'logo.png', $png.str_repeat("\0", 5 * 1024 * 1024 - strlen($png)))->assertOk();
});

/** A PNG that declares $width × $height pixels: the signature and the IHDR header, no pixels (none are ever decoded). */
function pngOf(int $width, int $height): string
{
    $header = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0);

    return "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header));
}

it('refuses a logo wider or taller than 4096 pixels, or whose size cannot be read (decision 78)', function () {
    $owner = company('owner@nour.test');
    upload($owner, 'logo.png', (string) base64_decode(PNG))->assertOk();
    $kept = logoPath($owner);
    $before = (int) DB::table('audit_logs')->max('id');

    // A 37-byte file can declare a picture of ten billion pixels, which a browser would try to decode.
    $refused = [
        'too wide' => pngOf(4097, 1),
        'too tall' => pngOf(1, 4097),
        'a decompression bomb' => pngOf(100000, 100000),
        'no width' => pngOf(0, 10),
        'an unreadable header' => "\x89PNG\r\n\x1a\n".str_repeat("\0", 64),
    ];
    foreach ($refused as $case => $content) {
        expect(upload($owner, 'logo.png', $content)->status())->toBe(422, $case);
        upload($owner, 'logo.png', $content)->assertJsonPath('code', 'file_invalid')
            ->assertJsonPath('errors.file.0', 'الملف يجب أن يكون PDF أو صورة JPEG أو PNG بحجم 5 ميغابايت أو أقل');
    }
    expect(logoPath($owner))->toBe($kept)->and(Storage::disk('local')->allFiles())->toBe([$kept])
        ->and((int) DB::table('audit_logs')->max('id'))->toBe($before);

    // 4096 on both sides is accepted, by its header alone.
    upload($owner, 'logo.png', pngOf(4096, 4096))->assertOk();
});

it('another company\'s user gets 404', function () {
    $a = company('owner@a.test');
    $b = company('owner@b.test');
    upload($a, 'logo.png', (string) base64_decode(PNG))->assertOk();
    $path = logoPath($a);

    // B has no logo: its own logo is not found, whoever of B asks, and A's file never answers.
    foreach ([$b, memberOf($b, 'viewer')] as $user) {
        send($user, 'GET', '/api/v1/settings/logo')->assertNotFound()->assertJsonPath('code', 'not_found');
    }
    send($b, 'GET', '/api/v1/me')->assertJsonPath('data.company_header.has_logo', false);
    // B's removal and upload touch only B.
    send($b, 'DELETE', '/api/v1/settings/logo')->assertOk();
    upload($b, 'logo.png', (string) base64_decode(PNG))->assertOk();
    expect(logoPath($a))->toBe($path)->and(Storage::disk('local')->exists((string) $path))->toBeTrue()
        ->and((string) logoPath($b))->toStartWith("tenants/{$b->tenant_id}/");
    send(memberOf($a, 'accountant'), 'GET', '/api/v1/settings/logo')->assertOk();

    // Only the owner changes it; the platform owner has no company logo.
    send(memberOf($a, 'viewer'), 'DELETE', '/api/v1/settings/logo')->assertForbidden();
    upload(memberOf($a, 'data_entry'), 'logo.png', (string) base64_decode(PNG))->assertForbidden();
    $id = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => Hash::make('password')]);
    send(User::forSignIn()->findOrFail($id), 'GET', '/api/v1/settings/logo')->assertForbidden()->assertJsonPath('code', 'forbidden');
    expect(logoPath($a))->toBe($path);
});
