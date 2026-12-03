<?php

namespace Tests\Support;

use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RegistrationService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The data of the isolation test (R-08, docs/tests.md section 3): two companies registered through
 * RegistrationService with the same company data, so each gets the same rows (currencies, default
 * branch, owner, and whatever later packages add to registration) and an id of A is a real record.
 * Only the owners' emails differ: an email is unique on the whole platform.
 */
final class TwoCompanies
{
    private function __construct(public readonly User $a, public readonly User $b) {}

    public static function make(): self
    {
        $company = ['name' => 'شركة النور للتجارة', 'legal_name' => 'شركة النور للتجارة م.خ.م',
            'tax_number' => '562345678', 'base_currency_code' => 'ILS'];
        $owner = fn (string $email) => app(RegistrationService::class)->register($company,
            ['name' => 'سامي خليل', 'email' => $email, 'phone' => '0599123456', 'password' => 'Nour-Trade-2026!']);

        $companies = new self($owner('owner@a.test'), $owner('owner@b.test'));
        Auth::forgetGuards(); // registration signs its owner in

        return $companies;
    }

    /** Runs $fn as company A, to read the ids a map line gives company B. */
    public function inA(callable $fn): mixed
    {
        return app(TenantContext::class)->run($this->a->tenant_id ?? throw new LogicException('A company\'s owner has a company.'), $fn);
    }

    /**
     * Every row of company A: its tenants row and its rows of each table with a tenant_id column,
     * read past the company scope, each table's rows in a fixed order.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function rowsOfA(): array
    {
        $tables = array_column(DB::select("select TABLE_NAME as name from information_schema.COLUMNS
            where TABLE_SCHEMA = database() and COLUMN_NAME = 'tenant_id' order by TABLE_NAME"), 'name');
        $rows = ['tenants' => DB::table('tenants')->where('id', $this->a->tenant_id)->get()];
        foreach ($tables as $table) {
            $rows[$table] = DB::table($table)->where('tenant_id', $this->a->tenant_id)->get();
        }

        return array_map(fn ($found) => array_values($found->map(fn ($row) => (array) $row)->sortBy(fn ($row) => json_encode($row))->all()), $rows);
    }

    /** @return list<string> the emails of A's users, which no answer to B may hold */
    public function emailsOfA(): array
    {
        return array_values(User::forSignIn()->where('tenant_id', $this->a->tenant_id)->get()->map(fn (User $user) => $user->email)->all());
    }
}
