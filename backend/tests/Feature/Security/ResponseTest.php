<?php

use App\Modules\Core\Enums\TenantStatus;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Models\Partner;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use App\Support\Rules\Amount;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Arch\Scan;
use Tests\Support\Books;
use Tests\Support\Browser;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
| SB-08: every response goes through a Resource, every error has the shape of conventions C4 with
| the Arabic message of lang/ar/errors.php, and nothing internal leaves the server. A 500 carries
| only the generic Arabic message and no code (owner's decision 8).
*/

uses(RefreshDatabase::class);

const UNEXPECTED = 'حدث خطأ غير متوقع';

/*
| The only responses allowed to carry a two-factor secret: setting it up shows the QR code and the
| key once, and the recovery codes once (screens S1, point 5). Nothing else may carry a field named
| like a password, a token, a secret or a recovery code.
*/
const SECRET_FIELDS_ALLOWED = [
    'POST api/v1/me/two-factor' => ['qr_svg', 'setup_key'],
    'POST api/v1/me/two-factor/confirm' => ['recovery_codes'],
    'POST api/v1/me/two-factor/recovery-codes' => ['recovery_codes'],
];

/**
 * The secret-named fields of a JSON body, at any depth, that $route may not return.
 *
 * @param  array<mixed>  $json
 * @return list<string>
 */
function secretFields(string $route, array $json): array
{
    $found = [];
    $walk = function (array $node) use (&$walk, &$found, $route): void {
        foreach ($node as $key => $value) {
            if (is_string($key) && preg_match('/password|secret|token|recovery|setup_key|qr_svg/i', $key) === 1
                && ! in_array($key, SECRET_FIELDS_ALLOWED[$route] ?? [], true)) {
                $found[] = $key;
            }
            if (is_array($value)) {
                $walk($value);
            }
        }
    };
    $walk($json);

    return $found;
}

/** A body as its values read, so a secret with a slash (a bcrypt hash) is found though JSON writes it \/. */
function unescaped(string $body): string
{
    return str_replace('\\/', '/', $body);
}

/** @return array<string, string> code => Arabic message, both tables of docs/rules.md section 6 */
function rulesErrorCodes(): array
{
    $rules = (string) file_get_contents(base_path('../docs/rules.md'));
    $section = (string) preg_replace('/^.*\n## 6\. Error codes\n(.*?)\n## 7\..*$/s', '$1', $rules);
    preg_match_all('/^\| `([a-z_]+)` \| \d{3} \| [^|]+ \| ([^|]+?) \|$/m', $section, $rows);

    return array_combine($rows[1], $rows[2]);
}

beforeEach(function () {
    Route::get('api/v1/test/boom', function () {
        throw new RuntimeException('SQLSTATE[42S22]: select password from users where id = 1 in /var/www/app/Secret.php');
    });
    Route::get('api/v1/test/resource', fn () => new JsonResource(['id' => 1]));
    Route::get('api/v1/test/{status}', function (string $status) {
        throw match ($status) {
            '401' => new AuthenticationException,
            '403' => new AuthorizationException('Policy InvoicePolicy::approve denied'),
            '404' => new ModelNotFoundException('No query results for model [App\Modules\Trade\Models\Invoice] 7'),
            '409' => new ApiException('period_locked', 409),
            '419' => new TokenMismatchException('CSRF token mismatch.'),
            '423' => new ApiException('company_read_only', 423),
            default => new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => '60']),
        };
    })->whereIn('status', ['401', '403', '404', '409', '419', '423', '429']);
    Route::post('api/v1/test/validate', function (Request $request) {
        Validator::make($request->only('amount', 'name'), ['amount' => ['required', new Amount], 'name' => ['required']])->validate();
    });
});

it('SB-08 leaks no secret and no internal error', function () {
    config(['app.debug' => true]); // the worst case: debug left on by mistake

    $response = getJson('api/v1/test/boom')->assertStatus(500);

    expect($response->json())->toBe(['message' => UNEXPECTED]);
    foreach (['SQLSTATE', 'select', 'password', 'RuntimeException', 'Exception', 'trace', '.php', 'line', base_path()] as $internal) {
        expect($response->getContent())->not->toContain($internal);
    }
    foreach (['403', '404'] as $status) {
        expect(getJson("api/v1/test/{$status}")->getContent())->not->toContain('Policy')
            ->and(getJson("api/v1/test/{$status}")->getContent())->not->toContain('App\\');
    }
});

it('SB-08 finds a secret-named field outside the two-factor setup responses', function () {
    expect(secretFields('GET api/v1/me', ['data' => ['user' => ['name' => 'x', 'password' => 'h', 'remember_token' => 't']]]))
        ->toBe(['password', 'remember_token'])
        ->and(secretFields('GET api/v1/users', ['data' => [['two_factor_secret' => 's', 'two_factor_recovery_codes' => 'c']]]))
        ->toBe(['two_factor_secret', 'two_factor_recovery_codes'])
        ->and(secretFields('POST api/v1/me/two-factor', ['data' => ['qr_svg' => '<svg/>', 'setup_key' => 'K']]))->toBe([])
        ->and(secretFields('POST api/v1/me/two-factor/confirm', ['data' => ['recovery_codes' => ['a']]]))->toBe([])
        ->and(secretFields('POST api/v1/me/two-factor', ['data' => ['recovery_codes' => ['a'], 'token' => 't']]))
        ->toBe(['recovery_codes', 'token'])
        ->and(array_keys(SECRET_FIELDS_ALLOWED))->toBe([
            'POST api/v1/me/two-factor', 'POST api/v1/me/two-factor/confirm', 'POST api/v1/me/two-factor/recovery-codes',
        ]);
});

it('SB-08 no GET route of the API returns a secret-named field', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && in_array('GET', $route->methods(), true)
            && ! str_starts_with($route->uri(), 'api/v1/test/') && $route->parameterNames() === []);

    foreach ($routes as $route) {
        $json = getJson($route->uri())->json() ?? [];
        expect(secretFields('GET '.$route->uri(), is_array($json) ? $json : []))->toBe([], $route->uri());
    }
    expect(secretFields('GET api/v1/test/resource', getJson('api/v1/test/resource')->json()))->toBe([]);
});

it('SB-08 no GET route answers a signed-in owner with a secret-named field', function () {
    $owner = Books::company(); // the walk above is a guest's: past the public list it reads 401 bodies alone
    CashAccount::factory()->create();
    $partner = Partner::factory()->create();
    $party = Books::line('1102', '100.00', '0', ['partner_id' => $partner->id]);
    $entry = Books::posting()->post(Books::draft([$party, Books::line('3101', '0', '100.00')]));
    $march = ['account_id' => $party['account_id'], 'date_from' => '2026-03-01', 'date_to' => '2026-03-31'];

    $plain = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/') && in_array('GET', $route->methods(), true)
            && ! str_starts_with($route->uri(), 'api/v1/test/') && $route->parameterNames() === [])
        ->map(fn ($route) => $route->uri())->values()->all();
    $read = [];
    foreach ([...$plain, 'api/v1/partners?include=balance', 'api/v1/cash-accounts?include=balance', "api/v1/partners/{$partner->id}",
        "api/v1/journal-entries/{$entry->id}", 'api/v1/reports/general-ledger?'.http_build_query(['filter' => $march])] as $uri) {
        Auth::forgetGuards();
        $response = actingAs($owner, 'web')->getJson($uri);
        if ($response->isOk() && str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            $read[] = $uri;
            expect(secretFields("GET {$uri}", (array) $response->json()))->toBe([], $uri);
        }
    }
    // The routes PK-06 adds or changes were read, not refused.
    expect(array_values(array_diff(['api/v1/partners', 'api/v1/taxes', 'api/v1/cash-accounts', 'api/v1/journal-entries', 'api/v1/accounts', 'api/v1/settings',
        'api/v1/partners?include=balance', 'api/v1/cash-accounts?include=balance', "api/v1/partners/{$partner->id}", "api/v1/journal-entries/{$entry->id}"], $read)))->toBe([])
        ->and(end($read))->toStartWith('api/v1/reports/general-ledger?');
});

it('SB-08 each status of conventions C4 has its shape', function (string $status, string $code) {
    $response = getJson("api/v1/test/{$status}")->assertStatus((int) $status);

    expect($response->json())->toBe(['message' => __('errors.'.$code), 'code' => $code])
        ->and(__('errors.'.$code))->toBe(rulesErrorCodes()[$code]);
})->with([
    ['401', 'unauthenticated'],
    ['403', 'forbidden'],
    ['404', 'not_found'],
    ['409', 'period_locked'],
    ['419', 'csrf_mismatch'],
    ['423', 'company_read_only'],
    ['429', 'too_many_attempts'],
]);

it('SB-08 keeps the Retry-After header of a 429', function () {
    getJson('api/v1/test/429')->assertStatus(429)->assertHeader('Retry-After', '60');
});

it('SB-08 answers an unknown API route with 404 not_found', function () {
    getJson('api/v1/no-such-route')->assertStatus(404)->assertExactJson(['message' => 'غير موجود', 'code' => 'not_found']);
});

it('SB-08 answers success as data', function () {
    getJson('api/v1/test/resource')->assertOk()->assertExactJson(['data' => ['id' => 1]]);
});

it('SB-08 answers 422 with validation_failed and the errors by field', function () {
    $response = postJson('api/v1/test/validate', ['amount' => '10.12345'])->assertStatus(422);

    expect($response->json('message'))->toBe('راجع الحقول المظللة')
        ->and($response->json('code'))->toBe('validation_failed')
        ->and(array_keys($response->json('errors')))->toBe(['amount', 'name'])
        ->and($response->json('errors.amount'))->toBe([__('errors.invalid_amount')]);
});

it('SB-08 answers 422 with the rule\'s own code when only that rule failed', function () {
    postJson('api/v1/test/validate', ['amount' => '1e3', 'name' => 'x'])->assertStatus(422)->assertExactJson([
        'message' => 'المبلغ غير صالح: أرقام فقط وبحد أقصى أربع خانات عشرية، ولا أكثر من خانات عملته',
        'code' => Amount::CODE,
        'errors' => ['amount' => ['المبلغ غير صالح: أرقام فقط وبحد أقصى أربع خانات عشرية، ولا أكثر من خانات عملته']],
    ]);
});

it('SB-08 answers an ApiException with its errors by field', function () {
    Route::post('api/v1/test/unbalanced', function () {
        throw new ApiException('entry_unbalanced', 422, ['lines' => ['القيد غير متوازن']]);
    });

    postJson('api/v1/test/unbalanced')->assertStatus(422)->assertExactJson([
        'message' => 'القيد غير متوازن: مجموع المدين لا يساوي مجموع الدائن',
        'code' => 'entry_unbalanced',
        'errors' => ['lines' => ['القيد غير متوازن']],
    ]);
});

it('SB-08 refuses an ApiException with an unknown code or a status outside 4xx', function (string $code, int $status) {
    expect(fn () => new ApiException($code, $status))->toThrow(LogicException::class);
})->with([['no_such_code', 409], ['period_locked', 500], ['period_locked', 200]]);

it('SB-08 every code of rules section 6 has its Arabic line in lang/ar/errors.php', function () {
    $lines = require lang_path('ar/errors.php');
    unset($lines['unexpected']); // the generic 500 message, not a code (owner's decision 8)
    unset($lines['password_too_long']); // the field message of password_weak over 72 bytes, not a code (decision 48)
    unset($lines['own_password'], $lines['own_email']); // field messages of validation_failed on the own row, not codes (decision 62)
    unset($lines['field_not_accepted']); // the field message of validation_failed on a field PUT /api/v1/settings does not accept, not a code (decision 69)
    unset($lines['two_factor_first']); // the field message of validation_failed on require_two_factor turned on without the user's own two-factor, not a code (decision 70)
    unset($lines['default_branch'], $lines['branch_inactive']); // field messages of validation_failed on the default branch and a switched-off one, not codes (decisions 64, 72)
    unset($lines['audit_range'], $lines['audit_record_type']); // field messages of validation_failed on the audit-log range and a record id without its table, not codes (decision 73)
    unset($lines['system_account'], $lines['account_has_children']); // field messages of validation_failed on a system account and a group with children, not codes (screens S2, point 4)
    unset($lines['base_currency_has_rates']); // the field message of validation_failed on a new base currency with stored rates, not a code (V-08, PK-04-P3-06)
    unset($lines['plan_inactive'], $lines['period_start'], $lines['period_end'], $lines['trial_extension'], $lines['subscription_not_running']); // field messages of validation_failed on the platform owner's subscription changes, not codes (PK-10-P3-01)
    unset($lines['confirm_name'], $lines['company_already_blocked'], $lines['company_not_blocked']); // field messages of validation_failed on the platform owner's block and unblock, not codes (PK-10-P3-07)
    unset($lines['entry_zero_total']); // a message of validation_failed on posting, not a code (R-01, PK-05-FX-03)
    unset($lines['reverse_not_booked'], $lines['reverse_before_entry'], $lines['reverse_date_invalid']); // messages of validation_failed on a reversal, not codes (V-16, PK-05-P3-04)
    unset($lines['registration_plan'], $lines['registration_plan_trial'], $lines['plan_used']); // field messages of validation_failed on the platform owner's plan changes, not codes (PK-10-P3-08)
    unset($lines['cash_ledger_kept'], $lines['control_account_kept']); // field messages of validation_failed on a cash ledger and a partner's account, not codes (V-19, V-17, PK-06-P3-01)
    unset($lines['default_tax'], $lines['tax_account_kept']); // field messages of validation_failed on a default tax and on an account a tax names, not codes (decision 103, V-18, PK-06-P3-02)
    unset($lines['cash_account_in_use']); // the field message of validation_failed on the type, currency or ledger of a used cash account, not a code (screens S3-04, PK-06-P3-05)
    unset($lines['control_account_invalid']); // the field message of validation_failed on a partner's control account, not a code (screens S3 point 3, PK-06-P3-03)
    unset($lines['cost_center_parent'], $lines['cost_center_used'], $lines['cost_center_has_children']); // field messages of validation_failed on a cost center, not codes (screens S2, point 4; PK-05-P3-08)
    unset($lines['invoice_account_invalid'], $lines['invoice_tax_invalid'], $lines['invoice_reference_purchase']); // field messages of validation_failed on an invoice's line account, line tax and reference, not codes (PK-07-P3-02)
    unset($lines['return_before_invoice']); // the field message of validation_failed on a return dated before its invoice, not a code (V-25, PK-07-P3-06)
    unset($lines['attachments_full']); // the field message of validation_failed on an 11th file, not a code (SB-09, PK-07-P3-07)

    expect(rulesErrorCodes())->toHaveCount(75)
        ->and($lines)->toBe(rulesErrorCodes())
        ->and(__('errors.unexpected'))->toBe(UNEXPECTED);
});

it('SB-08 every rule CODE in app/ has its Arabic line, so its 422 never turns into a 500', function () {
    expect(Scan::codesWithoutArabic(Scan::fixture('codes')))->toBe(['tests/Arch/fixtures/codes/Rules/Unknown.php:8  no_such_code'])
        ->and(Scan::codesWithoutArabic(Scan::backend().'/app'))->toBe([]);
});

it('SB-08 answers the other client errors in the shapes of conventions C4', function () {
    Route::get('api/v1/test/only-get', fn () => new JsonResource([]));
    Route::post('api/v1/test/too-large', function () {
        throw new PostTooLargeException;
    });
    Route::post('api/v1/test/abort-422', fn () => abort(422, 'internal text'));
    Route::post('api/v1/test/abort-400', fn () => abort(400, 'internal text'));

    postJson('api/v1/test/only-get')->assertStatus(404)->assertHeaderMissing('Allow')
        ->assertExactJson(['message' => 'غير موجود', 'code' => 'not_found']);
    postJson('api/v1/test/too-large')->assertStatus(422)->assertExactJson([
        'message' => rulesErrorCodes()['file_invalid'], 'code' => 'file_invalid',
        'errors' => ['file' => [rulesErrorCodes()['file_invalid']]],
    ]);
    postJson('api/v1/test/abort-422')->assertStatus(422)->assertExactJson([
        'message' => 'راجع الحقول المظللة', 'code' => 'validation_failed', 'errors' => [],
    ]);
    postJson('api/v1/test/abort-400')->assertStatus(400)->assertExactJson(['message' => UNEXPECTED]);
});

it('SB-08 a 409 or 423 raised without a code answers with a code and its Arabic message', function () {
    Route::post('api/v1/test/abort-409', fn () => abort(409, 'Invoice 7 is already approved'));
    Route::post('api/v1/test/conflict', function () {
        throw new ConflictHttpException('internal text');
    });
    Route::post('api/v1/test/abort-423', fn () => abort(423, 'internal text'));

    foreach (['abort-409', 'conflict'] as $route) {
        postJson("api/v1/test/{$route}")->assertStatus(409)->assertExactJson([
            'message' => rulesErrorCodes()['state_conflict'], 'code' => 'state_conflict',
        ]);
    }
    postJson('api/v1/test/abort-423')->assertStatus(423)->assertExactJson([
        'message' => rulesErrorCodes()['company_read_only'], 'code' => 'company_read_only',
    ]);
});

it('SB-08 a body past the size limit answers file_invalid on the field file', function () {
    Route::post('api/v1/test/upload', fn () => new JsonResource([]));
    $tooLarge = ['CONTENT_LENGTH' => (string) (PHP_INT_MAX >> 1), 'HTTP_ACCEPT' => 'application/json'];

    call('POST', 'api/v1/test/upload', [], [], [], $tooLarge)->assertStatus(422)->assertExactJson([
        'message' => rulesErrorCodes()['file_invalid'], 'code' => 'file_invalid',
        'errors' => ['file' => [rulesErrorCodes()['file_invalid']]],
    ]);
});

it('SB-08 answers in Arabic whatever the locale', function () {
    app()->setLocale('en');

    getJson('api/v1/test/404')->assertStatus(404)->assertExactJson(['message' => 'غير موجود', 'code' => 'not_found']);
    getJson('api/v1/test/boom')->assertStatus(500)->assertExactJson(['message' => UNEXPECTED]);
});

it('SB-08 does not log an ApiException as an error', function () {
    $log = Log::spy();

    getJson('api/v1/test/409')->assertStatus(409);
    getJson('api/v1/test/boom')->assertStatus(500);

    $log->shouldHaveReceived('error')->once(); // the 500 only
});

it('SB-08 no answer of PK-01 carries a secret field', function () {
    Notification::fake();
    $origin = ['Origin' => config('cors.allowed_origins')[0]];
    $email = 'owner@alamal.ps';
    $form = ['company' => ['name' => 'شركة الأمل للتجارة', 'base_currency_code' => 'ILS'],
        'user' => ['name' => 'سامي', 'email' => $email, 'password' => 'amal2026pass', 'password_confirmation' => 'amal2026pass']];
    $owner = fn (): User => User::forSignIn()->where('email', $email)->sole();
    $signIn = fn (array $extra = []) => postJson('/api/v1/login', ['email' => $email, 'password' => 'amal2026pass', ...$extra], $origin);
    /** @var array<string, TestResponse<Response>> $answers  "METHOD uri (case)" => the answer */
    $answers = [];

    // Each route of the contract on its success, and each refusal it gives a known user. Between
    // requests the guard is forgotten, so each reads its user from the session as a new process does.
    $answers['GET sanctum/csrf-cookie'] = getJson('/sanctum/csrf-cookie', $origin)->assertNoContent();
    $answers['POST api/v1/register'] = postJson('/api/v1/register', $form, $origin)->assertCreated();
    Auth::forgetGuards();
    $answers['GET api/v1/me'] = getJson('/api/v1/me', $origin)->assertOk();
    $answers['POST api/v1/email/verification-notification'] = postJson('/api/v1/email/verification-notification', [], $origin)->assertOk();
    $answers['POST api/v1/logout'] = postJson('/api/v1/logout', [], $origin)->assertOk();
    Auth::forgetGuards();
    $answers['POST api/v1/login (wrong password)'] = postJson('/api/v1/login', ['email' => $email, 'password' => 'wrong-password'], $origin)->assertStatus(422);
    $answers['POST api/v1/login'] = $signIn(['remember' => true])->assertOk();
    $remembered = (string) $owner()->getRememberToken(); // sign-out cycles it, so it is read while it is live
    Auth::forgetGuards();
    $answers['GET api/v1/me (remembered)'] = getJson('/api/v1/me', $origin)->assertOk();
    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $owner()->id, 'hash' => sha1($email)]);
    $answers['GET api/v1/email/verify/{id}/{hash}'] = getJson($link)->assertRedirect($origin['Origin'].'/?verified=1');
    postJson('/api/v1/logout', [], $origin)->assertOk();
    Auth::forgetGuards();
    $user = $owner();
    $tenant = Tenant::query()->findOrFail($user->tenant_id);
    app(TenantContext::class)->run($tenant->id, fn () => $user->forceFill(['locked_until' => now()->addMinutes(15)])->save());
    $answers['POST api/v1/login (locked)'] = $signIn()->assertStatus(429);
    app(TenantContext::class)->run($tenant->id, fn () => $user->forceFill(['locked_until' => null])->save());
    $tenant->forceFill(['status' => TenantStatus::Suspended])->save();
    $answers['POST api/v1/login (company blocked)'] = $signIn()->assertStatus(403);
    $answers['GET api/v1/me (company blocked)'] = actingAs($user, 'web')->getJson('/api/v1/me', $origin)->assertStatus(403);
    Auth::forgetGuards();
    $platformOwner = DB::table('users')->insertGetId(['tenant_id' => null, 'is_platform_owner' => true, 'name' => 'Owner',
        'email' => 'owner@platform.test', 'password' => bcrypt('platform2026pass'), 'remember_token' => 'platform-remember-token']);
    $answers['GET api/v1/me (platform owner)'] = actingAs(User::forSignIn()->findOrFail($platformOwner), 'web')->getJson('/api/v1/me')->assertOk();

    // The walk covers each route of the contract (PK-01 section 1), and each is a real route.
    $route = fn (string $key): string => (string) preg_replace('/ \(.*\)$/', '', $key);
    $walked = array_values(array_unique(array_map($route, array_keys($answers))));
    $routes = collect(Route::getRoutes()->getRoutes())->flatMap(fn ($r) => array_map(fn ($m) => "{$m} {$r->uri()}", $r->methods()))->all();
    expect($walked)->toBe(['GET sanctum/csrf-cookie', 'POST api/v1/register', 'GET api/v1/me', 'POST api/v1/email/verification-notification',
        'POST api/v1/logout', 'POST api/v1/login', 'GET api/v1/email/verify/{id}/{hash}'])
        ->and(array_diff($walked, $routes))->toBe([]);

    // No field named like a secret, and no secret's value: the passwords, the hash, the remember
    // tokens, nor any hidden column or sign-in counter by name.
    $secrets = ['amal2026pass', 'platform2026pass', (string) $owner()->password, $remembered, 'platform-remember-token',
        ...array_map(fn (string $field) => "\"{$field}\"", [...$owner()->getHidden(), 'failed_login_count', 'locked_until'])];
    expect($remembered)->not->toBe('');
    foreach ($answers as $key => $response) {
        $json = json_decode((string) $response->getContent(), true);
        expect(secretFields($route($key), is_array($json) ? $json : []))->toBe([], $key);
        foreach ($secrets as $secret) {
            expect(unescaped($response->getContent().' '.$response->headers->get('Location')))->not->toContain($secret);
        }
    }
});

it('SB-08 the two-factor answers carry a secret only where screens S1 point 5 allows it', function () {
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
    $tenant = Tenant::factory()->create();
    $user = app(TenantContext::class)->run($tenant->id, fn () => User::factory()->create(['email' => 'ahmad@alamal.ps']));
    app(TenantContext::class)->clear();
    $code = fn (string $secret, int $ahead = 0) => app(Google2FA::class)->oathTotp($secret, intdiv(now()->getTimestamp(), 30) + $ahead);
    /** @var array<string, TestResponse<Response>> $answers  "METHOD uri (case)" => the answer */
    $answers = [];

    try {
        $me = fn () => actingAs(User::forSignIn()->findOrFail($user->id), 'web');
        $answers['POST api/v1/me/two-factor'] = $me()->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
        $key = (string) $answers['POST api/v1/me/two-factor']->json('data.setup_key');
        $answers['POST api/v1/me/two-factor/confirm (wrong code)'] = $me()->postJson('/api/v1/me/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $answers['POST api/v1/me/two-factor/confirm'] = $me()->postJson('/api/v1/me/two-factor/confirm', ['code' => $code($key)])->assertOk();
        $answers['POST api/v1/me/two-factor (while on)'] = $me()->postJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertStatus(409);
        $answers['POST api/v1/me/two-factor/recovery-codes (wrong password)'] = $me()->postJson('/api/v1/me/two-factor/recovery-codes', ['current_password' => 'wrong'])->assertStatus(422);
        $answers['POST api/v1/me/two-factor/recovery-codes'] = $me()->postJson('/api/v1/me/two-factor/recovery-codes', ['current_password' => 'password'])->assertOk();
        $answers['GET api/v1/me (two-factor on)'] = $me()->getJson('/api/v1/me')->assertOk();
        Auth::forgetGuards();
        $browser = new Browser(Browser::frontend());
        $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();
        $answers['POST api/v1/login (two-factor)'] = $browser->send('POST', '/api/v1/login', ['email' => 'ahmad@alamal.ps', 'password' => 'password'])->assertOk();
        $answers['POST api/v1/two-factor-challenge (wrong code)'] = $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => '000000'])->assertStatus(422);
        $answers['POST api/v1/two-factor-challenge'] = $browser->send('POST', '/api/v1/two-factor-challenge', ['code' => $code($key, 1)])->assertOk();
        $answers['DELETE api/v1/me/two-factor'] = $me()->flushHeaders()->deleteJson('/api/v1/me/two-factor', ['current_password' => 'password'])->assertOk();
    } finally {
        app()['env'] = 'testing';
    }

    // Each secret leaves the server in the one answer that made it: the key once, each set of codes once.
    $made = [
        'POST api/v1/me/two-factor' => [$key],
        'POST api/v1/me/two-factor/confirm' => (array) $answers['POST api/v1/me/two-factor/confirm']->json('data.recovery_codes'),
        'POST api/v1/me/two-factor/recovery-codes' => (array) $answers['POST api/v1/me/two-factor/recovery-codes']->json('data.recovery_codes'),
    ];
    expect($made['POST api/v1/me/two-factor/confirm'])->toHaveCount(8)->and($made['POST api/v1/me/two-factor/recovery-codes'])->toHaveCount(8);
    foreach ($answers as $case => $response) {
        $route = (string) preg_replace('/ \(.*\)$/', '', $case);
        // An error names the field it is about (current_password), which is no secret: the data is walked.
        $data = (array) $response->json('data');
        expect(secretFields(isset($made[$case]) ? $route : $case, $data))->toBe([], $case);
        foreach ($made as $maker => $secrets) {
            foreach ($maker === $case ? [] : $secrets as $secret) {
                expect($response->getContent())->not->toContain($secret);
            }
        }
    }
});

it('SB-08 no answer of the user, role and account routes of PK-02 carries a secret field', function () {
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
    Notification::fake();
    $companies = TwoCompanies::make();
    $owner = $companies->a;
    $roles = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Role::query()->pluck('id', 'key')->all());
    $guest = function (): Browser {
        $browser = new Browser(Browser::frontend());
        $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();

        return $browser;
    };
    $signIn = function (string $email, string $password) use ($guest): Browser {
        $browser = $guest();
        $browser->send('POST', '/api/v1/login', ['email' => $email, 'password' => $password, 'remember' => true])->assertOk();

        return $browser;
    };
    $layla = ['name' => 'ليلى حداد', 'email' => 'layla@alamal.ps', 'phone' => null, 'role_id' => $roles['accountant'],
        'branch_id' => null, 'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026'];
    /** @var array<string, TestResponse<Response>> $answers  "METHOD uri (case)" => the answer */
    $answers = [];
    // Every hash, remember token and session id the database held at some point of the walk.
    $held = [];
    $hold = function () use (&$held): void {
        $held = [...$held, ...DB::table('users')->pluck('password')->all(), ...DB::table('users')->whereNotNull('remember_token')->pluck('remember_token')->all(),
            ...DB::table('sessions')->pluck('id')->all()];
    };

    try {
        $browser = $signIn($owner->email, TwoCompanies::PASSWORD);
        $signIn($owner->email, TwoCompanies::PASSWORD); // a second browser, for the session routes
        $answers['GET api/v1/roles'] = $browser->send('GET', '/api/v1/roles')->assertOk();
        $answers['POST api/v1/users'] = $browser->send('POST', '/api/v1/users', $layla)->assertCreated();
        $id = (int) $answers['POST api/v1/users']->json('data.id');
        $hold();
        $answers['GET api/v1/users/{user}'] = $browser->send('GET', "/api/v1/users/{$id}")->assertOk();
        $answers['PUT api/v1/users/{user}'] = $browser->send('PUT', "/api/v1/users/{$id}", [...$layla,
            'password' => 'Layla-New-2026', 'password_confirmation' => 'Layla-New-2026'])->assertOk();
        $answers['PUT api/v1/users/{user} (email taken)'] = $browser->send('PUT', "/api/v1/users/{$id}", [...$layla, 'email' => $owner->email])->assertStatus(422);
        $laylaBrowser = $signIn('layla@alamal.ps', 'Layla-New-2026');
        $hold();
        $answers['GET api/v1/users (names only)'] = $laylaBrowser->send('GET', '/api/v1/users')->assertOk();
        $answers['POST api/v1/users/{user}/deactivate'] = $browser->send('POST', "/api/v1/users/{$id}/deactivate")->assertOk();
        $answers['POST api/v1/users/{user}/activate'] = $browser->send('POST', "/api/v1/users/{$id}/activate")->assertOk();
        app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::query()->findOrFail($id)->forceFill([
            'two_factor_secret' => 'LAYLATWOFACTORKEY', 'two_factor_recovery_codes' => json_encode(['laylarecovery-code1']),
            'two_factor_confirmed_at' => now(),
        ])->save());
        $answers['GET api/v1/users (two-factor on)'] = $browser->send('GET', '/api/v1/users')->assertOk();
        $answers['GET api/v1/users/{user} (two-factor on)'] = $browser->send('GET', "/api/v1/users/{$id}")->assertOk();
        $answers['DELETE api/v1/users/{user}/two-factor'] = $browser->send('DELETE', "/api/v1/users/{$id}/two-factor")->assertOk();
        $answers['PUT api/v1/me'] = $browser->send('PUT', '/api/v1/me', ['name' => 'سامي', 'phone' => null])->assertOk();
        $hold();
        $answers['GET api/v1/me/sessions'] = $browser->send('GET', '/api/v1/me/sessions')->assertOk();
        $other = collect((array) $answers['GET api/v1/me/sessions']->json('data'))->firstWhere('is_current', false)['id'];
        $answers['DELETE api/v1/me/sessions/{id}'] = $browser->send('DELETE', "/api/v1/me/sessions/{$other}")->assertOk();
        $answers['DELETE api/v1/me/sessions'] = $browser->send('DELETE', '/api/v1/me/sessions')->assertOk();
        $hold();
        $answers['PUT api/v1/me/password (wrong current)'] = $browser->send('PUT', '/api/v1/me/password', ['current_password' => 'wrong-pass-1',
            'password' => 'Owner-New-2026', 'password_confirmation' => 'Owner-New-2026'])->assertStatus(422);
        $answers['PUT api/v1/me/password'] = $browser->send('PUT', '/api/v1/me/password', ['current_password' => TwoCompanies::PASSWORD,
            'password' => 'Owner-New-2026', 'password_confirmation' => 'Owner-New-2026'])->assertOk();
        $hold();
        $answers['POST api/v1/forgot-password'] = $guest()->send('POST', '/api/v1/forgot-password', ['email' => 'layla@alamal.ps'])->assertOk();
        $token = Password::broker()->createToken(User::forSignIn()->findOrFail($id));
        $reset = ['email' => 'layla@alamal.ps', 'password' => 'Layla-Reset-2026', 'password_confirmation' => 'Layla-Reset-2026'];
        $answers['POST api/v1/reset-password (wrong token)'] = $guest()->send('POST', '/api/v1/reset-password', [...$reset, 'token' => str_repeat('0', 64)])->assertStatus(422);
        $answers['POST api/v1/reset-password'] = $guest()->send('POST', '/api/v1/reset-password', [...$reset, 'token' => $token])->assertOk();
        $hold();
    } finally {
        app()['env'] = 'testing';
    }

    // The walk covers the 15 routes of PK-02's contract that the test above does not (the sign-in,
    // the challenge and the four two-factor routes of my account), and each is a real route.
    $route = fn (string $key): string => (string) preg_replace('/ \(.*\)$/', '', $key);
    $walked = array_values(array_unique(array_map($route, array_keys($answers))));
    $routes = collect(Route::getRoutes()->getRoutes())->flatMap(fn ($r) => array_map(fn ($m) => "{$m} {$r->uri()}", $r->methods()))->all();
    expect($walked)->toEqualCanonicalizing(['GET api/v1/roles', 'POST api/v1/users', 'GET api/v1/users/{user}', 'PUT api/v1/users/{user}',
        'GET api/v1/users', 'POST api/v1/users/{user}/deactivate', 'POST api/v1/users/{user}/activate', 'DELETE api/v1/users/{user}/two-factor',
        'PUT api/v1/me', 'GET api/v1/me/sessions', 'DELETE api/v1/me/sessions/{id}', 'DELETE api/v1/me/sessions', 'PUT api/v1/me/password',
        'POST api/v1/forgot-password', 'POST api/v1/reset-password'])
        ->and(array_diff($walked, $routes))->toBe([]);

    // No field named like a secret in the data, and no secret's value anywhere: the passwords, the
    // hashes, the remember tokens, the session ids, the reset token, the two-factor key and codes, nor
    // a hidden column by name.
    $secrets = [TwoCompanies::PASSWORD, 'Layla-Pass-2026', 'Layla-New-2026', 'Owner-New-2026', 'Layla-Reset-2026', $token,
        'LAYLATWOFACTORKEY', 'laylarecovery-code1', ...array_unique($held), ...array_map(fn (string $field) => "\"{$field}\"", [...$owner->getHidden(), 'failed_login_count', 'locked_until'])];
    expect(DB::table('sessions')->whereIn('id', $held)->count())->toBeGreaterThan(0); // the walk did hold sessions
    foreach ($answers as $key => $response) {
        expect(secretFields($route($key), (array) $response->json('data')))->toBe([], $key);
        foreach ($secrets as $secret) {
            expect(unescaped((string) $response->getContent()))->not->toContain((string) $secret);
        }
    }
});

it('SB-08 audit values never hold a secret field', function () {
    config(['session.driver' => 'database']);
    app()['env'] = 'local';
    Notification::fake();
    Storage::fake('local');
    $companies = TwoCompanies::make(); // registration: 139 created rows, the owner's hash among them
    $owner = $companies->a;
    $roles = app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Role::query()->pluck('id', 'key')->all());
    $code = fn (string $secret, int $ahead = 0) => app(Google2FA::class)->oathTotp($secret, intdiv(now()->getTimestamp(), 30) + $ahead);
    $guest = function (): Browser {
        $browser = new Browser(Browser::frontend());
        $browser->send('GET', '/sanctum/csrf-cookie')->assertNoContent();

        return $browser;
    };
    $signIn = function (string $email, string $password) use ($guest): Browser {
        $browser = $guest();
        $browser->send('POST', '/api/v1/login', ['email' => $email, 'password' => $password, 'remember' => true])->assertOk();

        return $browser;
    };
    // Every hash, remember token, two-factor column and session id the database held at some point.
    $held = [];
    $hold = function () use (&$held): void {
        foreach (['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'] as $column) {
            $held = [...$held, ...DB::table('users')->whereNotNull($column)->pluck($column)->all()];
        }
        $held = [...$held, ...DB::table('sessions')->pluck('id')->all()];
    };
    $layla = ['name' => 'ليلى حداد', 'email' => 'layla@alamal.ps', 'phone' => null, 'role_id' => $roles['accountant'],
        'branch_id' => null, 'password' => 'Layla-Pass-2026', 'password_confirmation' => 'Layla-Pass-2026'];

    // Every action of PK-01 to PK-03 that writes a row beside a password, a token or a two-factor secret.
    try {
        $guest()->send('POST', '/api/v1/login', ['email' => $owner->email, 'password' => 'wrong-password'])->assertStatus(422);
        $browser = $signIn($owner->email, TwoCompanies::PASSWORD);
        $hold();
        $id = (int) $browser->send('POST', '/api/v1/users', $layla)->assertCreated()->json('data.id');
        $browser->send('PUT', "/api/v1/users/{$id}", [...$layla, 'password' => 'Layla-New-2026', 'password_confirmation' => 'Layla-New-2026'])->assertOk();
        $hold();
        $key = (string) $browser->send('POST', '/api/v1/me/two-factor', ['current_password' => TwoCompanies::PASSWORD])->assertOk()->json('data.setup_key');
        $hold();
        $codes = (array) $browser->send('POST', '/api/v1/me/two-factor/confirm', ['code' => $code($key)])->assertOk()->json('data.recovery_codes');
        $hold();
        $codes = [...$codes, ...(array) $browser->send('POST', '/api/v1/me/two-factor/recovery-codes', ['current_password' => TwoCompanies::PASSWORD])
            ->assertOk()->json('data.recovery_codes')];
        $hold();
        $browser->send('DELETE', '/api/v1/me/two-factor', ['current_password' => TwoCompanies::PASSWORD])->assertOk();
        $browser->send('PUT', '/api/v1/me/password', ['current_password' => TwoCompanies::PASSWORD,
            'password' => 'Owner-New-2026', 'password_confirmation' => 'Owner-New-2026'])->assertOk();
        $hold();
        app(TenantContext::class)->run((int) $owner->tenant_id, fn () => User::query()->findOrFail($id)->forceFill([
            'two_factor_secret' => 'LAYLATWOFACTORKEY', 'two_factor_recovery_codes' => json_encode(['laylarecovery-code1']),
            'two_factor_confirmed_at' => now(),
        ])->save());
        $hold();
        $browser->send('DELETE', "/api/v1/users/{$id}/two-factor")->assertOk();
        $guest()->send('POST', '/api/v1/forgot-password', ['email' => 'layla@alamal.ps'])->assertOk();
        $token = Password::broker()->createToken(User::forSignIn()->findOrFail($id));
        $guest()->send('POST', '/api/v1/reset-password', ['email' => 'layla@alamal.ps', 'token' => $token,
            'password' => 'Layla-Reset-2026', 'password_confirmation' => 'Layla-Reset-2026'])->assertOk();
        $hold();
        $browser->send('PUT', '/api/v1/settings', ['company' => ['tax_number' => '562345679'],
            'settings' => ['company_email' => 'info@alamal.ps']])->assertOk();
        $browser->send('POST', '/api/v1/settings/logo', ['file' => UploadedFile::fake()->createWithContent('logo.png', (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))])->assertOk();
        $browser->send('POST', '/api/v1/logout')->assertOk();
        $reader = $signIn($owner->email, 'Owner-New-2026');
        $hold();
    } finally {
        app()['env'] = 'testing';
    }

    $secrets = [TwoCompanies::PASSWORD, 'wrong-password', 'Layla-Pass-2026', 'Layla-New-2026', 'Owner-New-2026', 'Layla-Reset-2026',
        $token, $key, 'LAYLATWOFACTORKEY', 'laylarecovery-code1', ...$codes, ...array_unique($held)];
    expect($codes)->toHaveCount(16);
    $clean = function (string $where, array $values, string $text) use ($secrets): void {
        expect(secretFields('audit values', $values))->toBe([], $where);
        foreach ($secrets as $secret) {
            expect(unescaped($text))->not->toContain((string) $secret);
        }
    };

    // As stored: every row of the walk, both value sets, at any depth.
    $rows = DB::table('audit_logs')->where('tenant_id', $owner->tenant_id)->orderBy('id')->get();
    $actions = $rows->map(fn ($row) => json_decode((string) $row->new_values, true)['action'] ?? null)->filter()->values()->all();
    foreach ($rows as $row) {
        $values = ['old' => json_decode((string) $row->old_values, true), 'new' => json_decode((string) $row->new_values, true)];
        $clean("row {$row->id} {$row->event} {$row->auditable_type}", $values, $row->old_values.' '.$row->new_values);
    }
    // The walk reached every kind of row and every security action.
    expect($rows->pluck('event')->unique()->values()->all())->toEqualCanonicalizing(['created', 'login_failed', 'login', 'updated', 'logout'])
        ->and($actions)->toEqualCanonicalizing(['password_changed', 'two_factor_on', 'recovery_codes_regenerated', 'two_factor_off',
            'password_changed', 'two_factor_off', 'password_reset']);

    // As answered by GET /api/v1/audit-logs, every page.
    $day = now($owner->tenant()->firstOrFail()->timezone);
    $read = 0;
    for ($page = 1; ; $page++) {
        $answer = $reader->send('GET', '/api/v1/audit-logs?'.http_build_query(['page' => $page, 'per_page' => 100,
            'filter' => ['date_from' => $day->copy()->subDay()->toDateString(), 'date_to' => $day->copy()->addDay()->toDateString()]]))->assertOk();
        $data = (array) $answer->json('data');
        if ($data === []) {
            break;
        }
        $read += count($data);
        $clean("page {$page}", $data, (string) $answer->getContent());
    }
    expect($read)->toBe($rows->count());

    // A hidden column of any audited model is a secret: it is never logged, by AuditLogger::SECRETS or the model's $auditExcept.
    foreach (Scan::auditedModels(app_path()) as $class) {
        $model = new $class;
        $except = (new ReflectionClass($model))->hasProperty('auditExcept')
            ? (array) (new ReflectionProperty($model, 'auditExcept'))->getValue($model) : [];
        expect(array_values(array_diff($model->getHidden(), [...AuditLogger::SECRETS, ...$except])))->toBe([], $class);
    }
});
