<?php

use App\Support\Casts\MoneyCast;
use App\Support\InvalidAmount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// PK-00 adds no table: the cast is tried on a table that lives only for this test.
beforeEach(function () {
    Schema::dropIfExists('money_cast_probes');
    Schema::create('money_cast_probes', function (Blueprint $table) {
        $table->id();
        $table->decimal('amount', 18, 4)->nullable();
    });
});

afterEach(fn () => Schema::dropIfExists('money_cast_probes'));

function moneyProbe(): Model
{
    return new class extends Model
    {
        protected $table = 'money_cast_probes';

        public $timestamps = false;

        protected $fillable = ['amount'];

        protected function casts(): array
        {
            return ['amount' => MoneyCast::class];
        }
    };
}

it('R-09 reads and writes a decimal(18,4) column as a four-decimal string', function () {
    $saved = moneyProbe()->newQuery()->create(['amount' => '1234.5']);
    $read = moneyProbe()->newQuery()->whereKey($saved->getKey())->firstOrFail();

    expect($saved->getAttribute('amount'))->toBe('1234.5000')
        ->and($read->getAttribute('amount'))->toBe('1234.5000')
        ->and($read->toArray()['amount'])->toBe('1234.5000')
        ->and(moneyProbe()->newQuery()->create(['amount' => '-0.0001'])->fresh()?->getAttribute('amount'))->toBe('-0.0001')
        ->and(moneyProbe()->newQuery()->create(['amount' => null])->fresh()?->getAttribute('amount'))->toBeNull();
});

it('R-09 refuses a float and five decimals on write', function (mixed $bad) {
    expect(fn () => moneyProbe()->newQuery()->create(['amount' => $bad]))->toThrow(InvalidAmount::class)
        ->and(moneyProbe()->newQuery()->count())->toBe(0);
})->with(['float' => 0.1, 'five decimals' => '1.00001', 'exponent' => '1e3', '15 digits' => '123456789012345']);
