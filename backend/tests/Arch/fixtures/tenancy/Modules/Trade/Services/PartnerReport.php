<?php

namespace Tests\Arch\fixtures\tenancy\Modules\Trade\Services;

use Illuminate\Database\Connection;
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
        Invoice::join('partners', 'partners.code', '=', 'invoices.partner_code')->get();
        Invoice::query()->join('partners', fn (JoinClause $join) => $join->on('partners.code', '=', 'invoices.partner_code')->where('invoices.tenant_id', 7))->get();
        app()->make('db.connection')->select('select 1');
        Invoice::query()->join('partners as s', fn (JoinClause $join) => $join->on('s.code', '=', 'invoices.partner_code')->where('invoices.tenant_id', 7))->get();
    }

    public function injected(Connection $connection): void {}

    /** Allowed: the join matches the company on both sides. */
    public function right(): void
    {
        Invoice::query()->join('partners', fn (JoinClause $join) => $join->on('partners.code', '=', 'invoices.partner_code')
            ->on('partners.tenant_id', '=', 'invoices.tenant_id'))->get();
        Invoice::query()->leftJoin('partners as p', fn (JoinClause $join) => $join->on('p.code', '=', 'invoices.partner_code')
            ->on('p.tenant_id', '=', 'invoices.tenant_id'))->get();
    }
}
