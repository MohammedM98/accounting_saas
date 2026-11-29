<?php

namespace Tests\Arch\fixtures\input\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    protected $fillable = ['name'];

    public static function seed(): void
    {
        Model::unguard();
    }
}
