<?php

use App\Support\Rules\Amount;
use Illuminate\Support\Facades\Validator;

function amountFails(mixed $value): bool
{
    return Validator::make(['amount' => $value], ['amount' => [new Amount]])->fails();
}

it('R-09 accepts 14 digits and 4 decimals and refuses 1e3, 10.12345 and 15 digits', function () {
    foreach (['0', '1', '-1', '0.1', '10.1234', '-10.1234', '12345678901234', '99999999999999.9999'] as $good) {
        expect(amountFails($good))->toBeFalse("accepts {$good}");
    }

    foreach (['1e3', '10.12345', '123456789012345', 0.1, 10, '+1', '.5', '1.', ' 1', '1 ', "1\n", '١٢٣', '1,000', [], true] as $bad) {
        expect(amountFails($bad))->toBeTrue('refuses '.json_encode($bad));
    }

    // An empty value is the job of `required`, as for every Laravel rule.
    expect(Validator::make(['amount' => ''], ['amount' => ['required', new Amount]])->fails())->toBeTrue();
});

it('R-09 fails with the code invalid_amount and its Arabic message', function () {
    $validator = Validator::make(['amount' => '1e3'], ['amount' => [new Amount]]);

    expect($validator->fails())->toBeTrue()
        ->and(Amount::CODE)->toBe('invalid_amount')
        ->and($validator->failed())->toHaveKey('amount.'.Amount::class)
        ->and($validator->errors()->first('amount'))
        ->toBe('المبلغ غير صالح: أرقام فقط وبحد أقصى أربع خانات عشرية، ولا أكثر من خانات عملته');
});
