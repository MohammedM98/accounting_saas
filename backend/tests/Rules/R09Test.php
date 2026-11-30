<?php

use App\Support\Rules\Amount;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRoutes;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
| R-09: every amount is a decimal string. The parts PK-00 can test: the Amount rule of a Form Request
| refuses an exponent, a fifth decimal and a fifteenth digit with 422 invalid_amount, and a Resource
| gives a decimal(18,4) column as a four-decimal string. PK-05 adds the line total ("0.1" three times)
| and the scan of every resource, once lines exist.
*/

beforeEach(fn () => TestRoutes::amounts());
afterEach(fn () => TestRoutes::drop());

it('R-09 refuses 1e3 and 10.12345 with invalid_amount', function (mixed $amount) {
    $message = 'المبلغ غير صالح: أرقام فقط وبحد أقصى أربع خانات عشرية';

    postJson('api/v1/test/amounts', ['amount' => $amount])->assertStatus(422)->assertExactJson([
        'message' => $message, 'code' => Amount::CODE, 'errors' => ['amount' => [$message]],
    ]);
    expect(DB::table(TestRoutes::TABLE)->count())->toBe(0);
})->with([
    'exponent as a string' => '1e3',
    'exponent as a number' => 1e3,
    'five decimals' => '10.12345',
    'a float' => 10.5,
    '15 digits' => '123456789012345',
]);

it('R-09 a resource gives money as a four-decimal string', function (string $sent, string $given) {
    $id = postJson('api/v1/test/amounts', ['amount' => $sent])->assertCreated()->assertExactJson([
        'data' => ['id' => 1, 'amount' => $given],
    ])->json('data.id');

    $read = getJson("api/v1/test/amounts/{$id}")->assertOk();

    expect($read->json('data.amount'))->toBe($given)
        ->and($read->getContent())->toContain('"amount":"'.$given.'"');
})->with([
    ['1234.5', '1234.5000'],
    ['0.1', '0.1000'],
    ['-0.0001', '-0.0001'],
    ['99999999999999.9999', '99999999999999.9999'],
]);

it('R-09 the rule tests of PK-00 carry their rule code in their names', function () {
    // Every test of these files proves its rule, so its name starts with the rule's code (tests.md section 1).
    $files = [
        'tests/Feature/Security/RoutesTest.php' => 'SB-01',
        'tests/Feature/Security/ConfigTest.php' => 'SB-(06|12)',
        'tests/Feature/Security/HeadersTest.php' => 'SB-10',
        'tests/Feature/Security/ResponseTest.php' => 'SB-08',
        'tests/Arch/InputTest.php' => 'SB-04',
        'tests/Arch/MoneyTest.php' => 'R-09',
        'tests/Arch/ResponseShapeTest.php' => 'SB-08',
        'tests/Rules/R09Test.php' => 'R-09',
    ];
    foreach ($files as $file => $code) {
        preg_match_all('/^\s*(?:it|test)\(\s*([\'"])((?:(?!\1)[^\\\\]|\\\\.)*)\1/m', (string) file_get_contents(base_path($file)), $names);
        expect($names[2])->not->toBeEmpty($file);
        foreach ($names[2] as $name) {
            expect(preg_match("/^{$code} /", $name))->toBe(1, "{$file}: '{$name}' does not start with {$code}");
        }
    }
});
