<?php

namespace Tests\Feature\Security\Export;

use App\Modules\Accounting\Models\Account;
use App\Modules\Core\Models\User;
use App\Support\Export\Exporter;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PdfText;
use Tests\Support\TwoCompanies;

use function Pest\Laravel\actingAs;

/*
| The exports of PK-04 under the security baseline (PK-04-P5-01): a name a user typed reaches a
| spreadsheet and the PDF as text, never a formula (formula injection); Chromium runs no script
| while it prints a page (decision 80). The other company's rows and the
| network are AccountsExportTest's.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

/** Names that a spreadsheet program reads as a formula when the cell is not text. */
const FORMULAS = ['=1+1', '+1+1', '-1+1', '@SUM(1,1)', '=HYPERLINK("http://evil.test","click")'];

/** The XML of the first sheet of the Excel file $xlsx. */
function sheetXml(string $xlsx): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $xlsx);
    try {
        return (string) file_get_contents("zip://{$path}#xl/worksheets/sheet1.xml");
    } finally {
        unlink($path);
    }
}

/** @return TestResponse<Response> */
function exportAs(User $user, string $format): TestResponse
{
    Auth::forgetGuards();

    return actingAs($user, 'web')->get("/api/v1/accounts/export?format={$format}", ['Accept' => 'application/json'])->assertOk();
}

it('an account named =1+1 is exported as text', function () {
    $owner = TwoCompanies::make()->a;
    app(TenantContext::class)->run((int) $owner->tenant_id, function () {
        $banks = Account::query()->where('code', '1110')->sole();
        foreach (FORMULAS as $i => $name) {
            Account::create(['parent_id' => $banks->id, 'code' => '111'.($i + 1), 'name_ar' => $name, 'name_en' => $name, 'type' => $banks->type,
                'normal_balance' => $banks->normal_balance, 'is_group' => false, 'level' => $banks->level + 1]);
        }
    });

    // Excel: each name is an inline string cell holding the name as typed; the sheet has no formula and no number at all.
    $sheet = sheetXml(exportAs($owner, 'xlsx')->streamedContent());
    foreach (FORMULAS as $name) {
        expect($sheet)->toContain('t="inlineStr"><is><t>'.htmlspecialchars($name, ENT_XML1 | ENT_COMPAT).'</t></is>');
    }
    foreach (['<f>', '<f ', '<v>', 't="n"', 't="str"'] as $notText) {
        expect($sheet)->not->toContain($notText);
    }

});

it('an account named as markup is printed as its text', function () {
    $owner = TwoCompanies::make()->a;
    $markup = 'a<i>x</i> & <b>y</b>z'; // Latin letters at both ends, so the cell's right-to-left order leaves the brackets as typed
    app(TenantContext::class)->run((int) $owner->tenant_id, fn () => Account::query()->where('code', '1101')->sole()->update(['name_ar' => $markup]));

    expect(PdfText::of((string) exportAs($owner, 'pdf')->getContent()))->toContain($markup);
});

it('Chromium runs no script while it prints a page (decision 80)', function () {
    View::addNamespace('fixtures', base_path('tests/Fixtures/views'));
    $owner = TwoCompanies::make()->a;

    $response = app(TenantContext::class)->run((int) $owner->tenant_id,
        fn () => app(Exporter::class)->pdf('fixtures::export-script', ['title' => 'صفحة فيها نص برمجي'], 'script'));

    $text = PdfText::of((string) $response->getContent());
    foreach (['INLINE', 'HANDLER', 'FRAME'] as $way) {
        expect($text)->toContain("{$way} DID NOT RUN")->and($text)->not->toContain("{$way} RAN");
    }
});
