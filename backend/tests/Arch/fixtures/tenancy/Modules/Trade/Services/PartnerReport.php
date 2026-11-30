<?php

namespace Tests\Arch\fixtures\tenancy\Modules\Trade\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\JoinClause;
use Tests\Arch\fixtures\tenancy\Modules\Trade\Models\Invoice;

/** Joins that never match the company, and connections taken by injection (PK-00-P7-01). */
class PartnerReport
{
    public function __construct(private ConnectionInterface $db) {}

    public function wrong(): void
    {
        Invoice::query()->join('partners', 'partners.code', '=', 'invoices.partner_code')->get();
        Invoice::query()->leftJoin('partners', fn (JoinClause $join) => $join->on('partners.code', '=', 'invoices.partner_code'))->get();
        $this->db->select('select 1');
        app('db')->select('select 1');
    }

    /** Allowed: the join matches the company on both sides. */
    public function right(): void
    {
        Invoice::query()->join('partners', fn (JoinClause $join) => $join->on('partners.code', '=', 'invoices.partner_code')
            ->on('partners.tenant_id', '=', 'invoices.tenant_id'))->get();
    }
}
