<?php

namespace Tests\Unit\Support\AmountInWords;

use App\Modules\Accounting\Models\Currency;
use App\Support\AmountInWords;
use App\Support\InvalidAmount;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Books;

/*
| The amount in Arabic words of a printed invoice (docs/packages/PK-07.md section 1, PK-07-P3-05; owner's decision 41): the words agree
| with their currency's noun in number and gender, the fraction is read as a whole number of the sub-unit, strings only.
*/

uses(RefreshDatabase::class);

afterEach(fn () => app(TenantContext::class)->clear());

function words(mixed $amount, string $code = 'ILS'): string
{
    return AmountInWords::ar($amount, $code);
}

it('1682.0000 ILS is فقط ألف وستمئة واثنان وثمانون شيكلاً لا غير', function () {
    expect(words('1682.0000'))->toBe('فقط ألف وستمئة واثنان وثمانون شيكلاً لا غير');
});

it('1473.2000 ILS is فقط ألف وأربعمئة وثلاثة وسبعون شيكلاً وعشرون أغورة لا غير', function () {
    expect(words('1473.2000'))->toBe('فقط ألف وأربعمئة وثلاثة وسبعون شيكلاً وعشرون أغورة لا غير');
});

it('1250.0000 JOD is فقط ألف ومئتان وخمسون ديناراً لا غير', function () {
    expect(words('1250.0000', 'JOD'))->toBe('فقط ألف ومئتان وخمسون ديناراً لا غير');
});

it('1.2500 JOD reads 250 fils and 10.1250 ILS rounds to 13 agorot', function () {
    expect(words('1.2500', 'JOD'))->toBe('فقط دينار واحد ومئتان وخمسون فلساً لا غير')
        ->and(words('10.1250'))->toBe('فقط عشرة شواكل وثلاث عشرة أغورة لا غير')
        // Rounding may carry into the units.
        ->and(words('1.9950'))->toBe('فقط شيكلان لا غير');
});

it('0.5000 USD is فقط خمسون سنتاً لا غير', function () {
    expect(words('0.5000', 'USD'))->toBe('فقط خمسون سنتاً لا غير');
});

it('1000000.0000 ILS is فقط مليون شيكل لا غير', function () {
    expect(words('1000000.0000'))->toBe('فقط مليون شيكل لا غير');
});

it('agrees the noun with its number: one, two, three to ten, eleven to ninety-nine, hundreds', function (string $amount, string $words, string $code = 'ILS') {
    expect(words($amount, $code))->toBe("فقط {$words} لا غير");
})->with([
    ['0', 'صفر شيكل'],
    ['1', 'شيكل واحد'],
    ['2', 'شيكلان'],
    ['3', 'ثلاثة شواكل'],
    ['8', 'ثمانية دولارات', 'USD'],
    ['10', 'عشرة دنانير', 'JOD'],
    ['11', 'أحد عشر شيكلاً'],
    ['12', 'اثنا عشر شيكلاً'],
    ['19', 'تسعة عشر شيكلاً'],
    ['20', 'عشرون شيكلاً'],
    ['21', 'واحد وعشرون شيكلاً'],
    ['100', 'مئة شيكل'],
    ['101', 'مئة وشيكل واحد'],
    ['102', 'مئة وشيكلان'],
    ['105', 'مئة وخمسة شواكل'],
    ['111', 'مئة وأحد عشر شيكلاً'],
    // The dual drops its nun before the noun it is annexed to, and only there.
    ['200', 'مئتا شيكل'],
    ['201', 'مئتان وشيكل واحد'],
    ['1200', 'ألف ومئتا شيكل'],
    ['2000', 'ألفا شيكل'],
    ['2300', 'ألفان وثلاثمئة شيكل'],
    ['3000', 'ثلاثة آلاف شيكل'],
    ['11000', 'أحد عشر ألف شيكل'],
    ['25300', 'خمسة وعشرون ألفاً وثلاثمئة شيكل'],
    ['100000', 'مئة ألف شيكل'],
    ['101000', 'مئة وواحد ألف شيكل'],
    ['200000', 'مئتا ألف شيكل'],
    ['1000001', 'مليون وشيكل واحد'],
    ['2000000', 'مليونا شيكل'],
    ['5000003', 'خمسة ملايين وثلاثة شواكل'],
    // The feminine sub-unit.
    ['0.01', 'أغورة واحدة'],
    ['0.02', 'أغورتان'],
    ['0.03', 'ثلاث أغورات'],
    ['0.08', 'ثماني أغورات'],
    ['0.10', 'عشر أغورات'],
    ['0.11', 'إحدى عشرة أغورة'],
    ['0.12', 'اثنتا عشرة أغورة'],
    ['0.18', 'ثماني عشرة أغورة'],
    ['0.21', 'إحدى وعشرون أغورة'],
    ['0.28', 'ثمانٍ وعشرون أغورة'],
    ['0.99', 'تسع وتسعون أغورة'],
    // The sub-unit of three places.
    ['4.001', 'أربعة دنانير وفلس واحد', 'JOD'],
    ['4.200', 'أربعة دنانير ومئتا فلس', 'JOD'],
    ['0.005', 'خمسة فلوس', 'JOD'],
]);

it('reads the whole range of decimal(18,4)', function () {
    expect(words('99999999999999.99'))->toBe('فقط تسعة وتسعون تريليوناً وتسعمئة وتسعة وتسعون ملياراً وتسعمئة وتسعة وتسعون مليوناً '
        .'وتسعمئة وتسعة وتسعون ألفاً وتسعمئة وتسعة وتسعون شيكلاً وتسع وتسعون أغورة لا غير')
        ->and(words('10000000000000'))->toBe('فقط عشرة تريليونات شيكل لا غير');
});

it('another currency takes its Arabic name and its fraction as digits', function () {
    Books::company();
    Currency::factory()->create(['code' => 'EUR', 'name_ar' => 'يورو', 'decimal_places' => 2]);
    Currency::factory()->create(['code' => 'KWD', 'name_ar' => 'دينار كويتي', 'decimal_places' => 3]);
    Currency::factory()->create(['code' => 'JPY', 'name_ar' => 'ين', 'decimal_places' => 0]);

    expect(words('1250.0500', 'EUR'))->toBe('فقط ألف ومئتان وخمسون يورو و05/100 لا غير')
        ->and(words('7.0000', 'EUR'))->toBe('فقط سبعة يورو لا غير')
        ->and(words('0.2500', 'EUR'))->toBe('فقط صفر يورو و25/100 لا غير')
        ->and(words('12.3450', 'KWD'))->toBe('فقط اثنا عشر دينار كويتي و345/1000 لا غير')
        ->and(words('11.5000', 'JPY'))->toBe('فقط اثنا عشر ين لا غير');
});

it('refuses a float and a negative amount', function (mixed $amount) {
    expect(fn () => words($amount))->toThrow(InvalidAmount::class);
})->with(['a float' => 10.5, 'a whole float' => 10.0, 'an integer' => 10, 'a negative amount' => '-1.0000', 'an exponent' => '1e3', 'five decimals' => '1.00001']);
