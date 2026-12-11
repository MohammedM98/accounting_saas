<?php

namespace App\Modules\Accounting\Http\Resources;

use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Support\ControlAccounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A line of a journal entry in GET /api/v1/journal-entries/{id} (S2-06, S2-07): its account, cost
 * center and currency as the screens show them, the amounts as four-decimal strings and the rate as
 * an eight-decimal string. A draft's base amounts are 0 until posting (R-06). The account is a control
 * account (ControlAccounts, V-15) when S2-06 shows the line's partner column.
 *
 * @mixin JournalLine
 */
final class JournalLineResource extends JsonResource
{
    public function __construct(JournalLine $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'line_no' => $this->line_no,
            'account' => ['id' => $this->account->id, 'code' => $this->account->code, 'name_ar' => $this->account->name_ar,
                'is_control' => app(ControlAccounts::class)->isControl($this->account->id)],
            'partner' => $this->partner ? ['id' => $this->partner->id, 'code' => $this->partner->code, 'name' => $this->partner->name] : null,
            'cost_center' => $this->costCenter ? ['id' => $this->costCenter->id, 'code' => $this->costCenter->code, 'name' => $this->costCenter->name] : null,
            'description' => $this->description,
            'currency' => ['id' => $this->currency->id, 'code' => $this->currency->code, 'decimal_places' => $this->currency->decimal_places],
            'exchange_rate' => $this->exchange_rate,
            'debit' => $this->debit,
            'credit' => $this->credit,
            'base_debit' => $this->base_debit,
            'base_credit' => $this->base_credit,
        ];
    }
}
