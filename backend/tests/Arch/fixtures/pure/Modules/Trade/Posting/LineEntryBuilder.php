<?php

namespace Tests\Arch\fixtures\pure\Modules\Trade\Posting;

use Illuminate\Database\Eloquent\Builder;

final class LineEntryBuilder
{
    public function build(object $invoice): array
    {
        return $invoice->items()->get()->all();
    }

    public function scope(Builder $query): Builder
    {
        return $query;
    }
}
