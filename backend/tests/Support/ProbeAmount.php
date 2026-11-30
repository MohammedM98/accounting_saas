<?php

namespace Tests\Support;

use App\Support\Casts\MoneyCast;
use Illuminate\Database\Eloquent\Model;

/**
 * The row of the TestRoutes table: a decimal(18,4) column read through MoneyCast (R-09).
 *
 * @property int $id
 * @property string $amount
 */
final class ProbeAmount extends Model
{
    protected $table = TestRoutes::TABLE;

    public $timestamps = false;

    protected $fillable = ['amount'];

    protected function casts(): array
    {
        return ['amount' => MoneyCast::class];
    }
}
