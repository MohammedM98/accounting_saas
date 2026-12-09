<?php

namespace Tests\Feature\Accounting\AccountsExport;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\Export\Exporter;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PdfText;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
| The first file answer of the program (screens S1, point 2; docs/packages/PK-04.md, PK-04-P3-04):
| Support\Export\Exporter writes Excel through openspout, every cell a string, and prints a PDF from a
| Blade view with headless Chromium, right to left, off the network; GET /api/v1/accounts/export
| answers the whole chart in tree order with the screen's filters, not paged.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => Notification::fake());
afterEach(fn () => app(TenantContext::class)->clear());

/** A company registered as S1-02 does it, with the seeded chart; its owner. */
function company(string $name = 'شركة النور للتجارة', string $email = 'owner@nour.test'): User
{
    $owner = app(RegistrationService::class)->register(['name' => $name, 'base_currency_code' => 'ILS'],
        ['name' => 'سامي خليل', 'email' => $email, 'password' => 'nour2026pass']);
    Auth::forgetGuards(); // registration signs its owner in

    return $owner;
}

/**
 * @template T
 *
 * @param  callable(): T  $fn
 * @return T
 */
function inCompanyOf(User $user, callable $fn): mixed
{
    return app(TenantContext::class)->run((int) $user->tenant_id, $fn);
}

function member(User $owner, string $role): User
{
    return inCompanyOf($owner, fn () => User::factory()->role($role)->create(['email' => "{$role}.{$owner->tenant_id}@nour.test"]));
}

/** Adds a final account under the group $parent of $owner's company. */
function addAccount(User $owner, string $parent, string $code, string $name): void
{
    inCompanyOf($owner, function () use ($parent, $code, $name) {
        $group = Account::query()->where('code', $parent)->sole();
        Account::create(['parent_id' => $group->id, 'code' => $code, 'name_ar' => $name, 'name_en' => $name, 'type' => $group->type,
            'normal_balance' => $group->normal_balance, 'is_group' => false, 'level' => $group->level + 1]);
    });
}

/** @return TestResponse<Response> */
function export(User $user, string $query): TestResponse
{
    Auth::forgetGuards(); // Sanctum's guard keeps the last user between calls of one test

    return actingAs($user, 'web')->get("/api/v1/accounts/export?{$query}", ['Accept' => 'application/json']);
}

/**
 * The rows of the first sheet of an Excel file, each a list of its cells.
 *
 * @return list<list<Cell>>
 */
function sheetCells(string $xlsx): array
{
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $xlsx);
    try {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_values($row->cells);
            }
            break;
        }
        $reader->close();

        return $rows;
    } finally {
        unlink($path);
    }
}

/**
 * @return list<list<mixed>>
 */
function sheetRows(string $xlsx): array
{
    return array_map(fn (array $cells) => array_map(fn ($cell) => $cell->getValue(), $cells), sheetCells($xlsx));
}

/** @return list<array<string, mixed>> */
function chart(): array
{
    return require database_path('data/chart_of_accounts_ps.php');
}

it('exports 52 rows to xlsx in tree order', function () {
    $owner = company();

    $response = export($owner, 'format=xlsx')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain('.xlsx');
    $rows = sheetRows($response->streamedContent());
    expect($rows)->toHaveCount(53)
        ->and($rows[0])->toBe(['الرمز', 'اسم الحساب', 'النوع', 'رئيسي / فرعي', 'العملة', 'حساب نظام', 'الحالة'])
        ->and(array_column(array_slice($rows, 1), 0))->toBe(array_column(chart(), 'code'))
        ->and($rows[1])->toBe(['1', 'الأصول', 'أصول', 'حساب رئيسي', 'أي عملة', '', 'نشط'])
        ->and($rows[4])->toBe(['1102', 'ذمم العملاء', 'أصول', 'حساب فرعي', 'أي عملة', 'ذمم العملاء', 'نشط']);
});

it('keeps a child under its parent though its code sorts before another group, and follows the filters', function () {
    $owner = company();
    addAccount($owner, '12', '1100', 'معدات المستودع'); // under 12, though "1100" sorts before 1101 of group 11

    $codes = array_column(array_slice(sheetRows(export($owner, 'format=xlsx')->assertOk()->streamedContent()), 1), 0);
    expect(array_search('1100', $codes, true))->toBe(array_search('12', $codes, true) + 1); // code order would put it after 11

    $assets = array_column(array_slice(sheetRows(export($owner, 'format=xlsx&filter[type]=asset&filter[is_group]=0&sort=-code')->assertOk()->streamedContent()), 1), 0);
    expect($assets)->toBe(['1209', '1203', '1202', '1201', '1100', '1107', '1106', '1105', '1104', '1103', '1102', '1101']);

    $found = sheetRows(export($owner, 'format=xlsx&search='.urlencode('شيكات'))->assertOk()->streamedContent());
    expect(array_column(array_slice($found, 1), 0))->toBe(['1103', '1104', '2102']);

    // The screen loads its tree one level at a time; that level does not narrow the file.
    expect(sheetRows(export($owner, 'format=xlsx&filter[parent_id]=null')->assertOk()->streamedContent()))->toHaveCount(54);
});

it('dates the file and the page in the company\'s own time zone', function () {
    $owner = company();
    inCompanyOf($owner, fn () => Tenant::query()->whereKey($owner->tenant_id)->update(['timezone' => 'Pacific/Kiritimati']));
    travelTo(CarbonImmutable::parse('2026-12-08 13:00', 'UTC')); // 8 December in Hebron, 9 December at UTC+14

    $response = export($owner, 'format=pdf')->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('2026-12-09')
        ->and(PdfText::of((string) $response->getContent()))->toContain('09/12/2026');
});

it('an amount cell is the text 1234.5000, never a number', function () {
    $response = inCompanyOf(company(), fn () => app(Exporter::class)->xlsx('test', ['المبلغ', 'البيان'], [['1234.5000', '=1+1']]));
    $xlsx = TestResponse::fromBaseResponse($response)->streamedContent();

    $cells = sheetCells($xlsx);
    expect($cells[1][0])->toBeInstanceOf(StringCell::class)
        ->and($cells[1][0]->getValue())->toBe('1234.5000');
    // The sheet itself: both cells are inline text, and no cell is a formula or a number.
    $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $xlsx);
    $sheet = (string) file_get_contents("zip://{$path}#xl/worksheets/sheet1.xml");
    unlink($path);
    expect($sheet)->toMatch('/<c r="A2"[^>]* t="inlineStr"><is><t>1234\.5000<\/t><\/is><\/c>/')
        ->toMatch('/<c r="B2"[^>]* t="inlineStr"><is><t>=1\+1<\/t><\/is><\/c>/')
        ->and($sheet)->not->toContain('<f>')
        ->and($sheet)->not->toContain('<v>');
});

it('exports a PDF whose text holds the Arabic names', function () {
    $owner = company();

    $response = export($owner, 'format=pdf')->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment;')->toContain('.pdf')
        ->and($response->getContent())->toStartWith('%PDF-');
    $text = PdfText::of((string) $response->getContent());
    expect($text)->toContain('شجرة الحسابات')->toContain('شركة النور للتجارة')->toContain('صفحة')->toContain('أي عملة');
    foreach (chart() as $row) {
        expect($text)->toContain($row['name_ar']);
    }
});

it('the PDF page loads nothing from the network (a host name and an IP address)', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error) ?: throw new RuntimeException((string) $error);
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
    View::addNamespace('fixtures', base_path('tests/Fixtures/views'));
    $owner = company();

    $response = inCompanyOf($owner, fn () => app(Exporter::class)->pdf('fixtures::export-outside', ['title' => 'صفحة من الخارج', 'port' => $port], 'outside'));

    expect($response->getContent())->toStartWith('%PDF-')
        ->and(PdfText::of((string) $response->getContent()))->toContain('صفحة تطلب ملفات من الخارج')
        ->and(@stream_socket_accept($server, 0))->toBeFalse();
    fclose($server);
});

it('the PDF holds no file path', function () {
    $owner = company();

    $pdf = PdfText::raw((string) export($owner, 'format=pdf')->assertOk()->getContent());

    expect($pdf)->not->toContain('file:')
        ->and($pdf)->not->toContain(rtrim(sys_get_temp_dir(), '/').'/')
        ->and($pdf)->not->toContain(base_path())
        ->and($pdf)->not->toContain('.html');
});

it('another company\'s accounts never appear', function () {
    $nour = company();
    $amal = company('شركة الأمل', 'owner@amal.test');
    addAccount($nour, '11', '1108', 'صندوق فرع نابلس');
    addAccount($amal, '11', '1108', 'صندوق فرع جنين');

    $xlsx = sheetRows(export($amal, 'format=xlsx')->assertOk()->streamedContent());
    $pdf = PdfText::of((string) export($amal, 'format=pdf')->assertOk()->getContent());

    expect($xlsx)->toHaveCount(54)
        ->and(array_column($xlsx, 1))->toContain('صندوق فرع جنين')
        ->and(array_column($xlsx, 1))->not->toContain('صندوق فرع نابلس')
        ->and($pdf)->toContain('صندوق فرع جنين')->toContain('شركة الأمل')
        ->and($pdf)->not->toContain('صندوق فرع نابلس')
        ->and($pdf)->not->toContain('شركة النور');
});

it('a viewer may export', function () {
    $owner = company();

    expect(sheetRows(export(member($owner, 'viewer'), 'format=xlsx')->assertOk()->streamedContent()))->toHaveCount(53);
    export(member($owner, 'data_entry'), 'format=xlsx')->assertForbidden()->assertJson(['code' => 'forbidden']);
    export($owner, 'format=csv')->assertUnprocessable()->assertJson(['code' => 'validation_failed'])->assertJsonValidationErrors('format');
    export($owner, '')->assertUnprocessable()->assertJsonValidationErrors('format');
    export($owner, 'format=xlsx&filter[type]=cash')->assertUnprocessable()->assertJsonValidationErrors('filter.type');
});

// AUDIT-FX-02: owner point 24 (a), (b) and (d) of PK-04-P3-04.

it('a PDF export is limited to 5 a minute per user, with the Arabic 429; Excel and another user are not counted', function () {
    config(['export.chromium' => base_path('tests/Fixtures/bin/chromium-prints')]);
    $owner = company();
    $viewer = member($owner, 'viewer');

    for ($i = 0; $i < 5; $i++) {
        export($owner, 'format=pdf')->assertOk();
    }
    export($owner, 'format=pdf')->assertStatus(429)->assertHeader('Retry-After')
        ->assertExactJson(['message' => __('errors.too_many_attempts', [], 'ar'), 'code' => 'too_many_attempts']);

    export($owner, 'format=xlsx')->assertOk();
    // The format the controller reads, from a JSON body too, is the one the limiter counts.
    Auth::forgetGuards();
    actingAs($owner, 'web')->json('GET', '/api/v1/accounts/export', ['format' => 'pdf'])->assertStatus(429);
    export($viewer, 'format=pdf')->assertOk();
});

it('a Chromium that passes the time limit leaves no helper process behind', function () {
    $pids = (string) tempnam(sys_get_temp_dir(), 'pids');
    putenv("EXPORT_TEST_PIDS={$pids}");
    $_SERVER['EXPORT_TEST_PIDS'] = $pids; // Symfony's Process passes on what both getenv() and $_SERVER hold
    config(['export.chromium' => base_path('tests/Fixtures/bin/chromium-hangs'), 'export.timeout' => 1]);
    $owner = company();
    $alive = function (int $pid): bool {
        $stat = @file_get_contents("/proc/{$pid}/stat");

        return is_string($stat) && preg_match('/^\d+ \(.*\) Z /', $stat) !== 1; // a zombie has ended
    };

    try {
        expect(fn () => inCompanyOf($owner, fn () => app(Exporter::class)->pdf('print.accounts', ['title' => 'ش', 'headers' => [], 'rows' => []], 'ش')))
            ->toThrow(ProcessTimedOutException::class);
        $helper = (int) trim((string) file_get_contents($pids));
        expect($helper)->toBeGreaterThan(0);
        usleep(200_000);
        expect($alive($helper))->toBeFalse();
    } finally {
        putenv('EXPORT_TEST_PIDS');
        unset($_SERVER['EXPORT_TEST_PIDS']);
        foreach (array_filter(array_map('intval', file($pids) ?: [])) as $pid) {
            @posix_kill($pid, SIGKILL);
        }
        @unlink($pids);
    }
});

it('an Excel file that fails midway answers an error and leaves no partial file', function () {
    // What this process opened in the temporary folder during the export, by its entry there: the
    // Exporter's own folder, and openspout's should it ever write outside it. Another process may write
    // to the temporary folder at any time, an export of its own included, so the test looks only at these.
    $tmp = rtrim(sys_get_temp_dir(), '/').'/';
    $open = function () use ($tmp): array {
        $entries = [];
        foreach (glob('/proc/self/fd/*') ?: [] as $fd) {
            $file = (string) @readlink($fd);
            if (str_starts_with($file, $tmp)) {
                $entries[] = $tmp.explode('/', substr($file, strlen($tmp)))[0];
            }
        }

        return array_unique($entries);
    };
    $before = $open();
    $writing = [];
    $rows = (function () use ($open, $before, &$writing) {
        yield ['1', 'الأصول'];
        $writing = array_values(array_diff($open(), $before));
        throw new RuntimeException('The rows could not be read.');
    })();

    $build = fn () => TestResponse::fromBaseResponse(inCompanyOf(company(), fn () => app(Exporter::class)->xlsx('test', ['الرمز', 'الاسم'], $rows)))->streamedContent();

    expect($build)->toThrow(RuntimeException::class, 'The rows could not be read.')
        ->and($writing)->toHaveCount(1) // one folder, so the check below cannot pass vacuously
        ->and(basename($writing[0]))->toStartWith('export-')
        ->and(file_exists($writing[0]))->toBeFalse();
});
