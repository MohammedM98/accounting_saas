<?php

use App\Modules\Accounting\Services\DefaultTaxes;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
| PK-06-P2-01: every company that existed before PK-06 and has no tax gets what registration now
| seeds, by running DefaultTaxes as that company with its owner, one transaction per company. A
| company with a tax is left alone; a default already set is never overwritten. A company without
| vat_output and vat_input (a system account is always final, accounts_system_key_check), or without
| an owner, is skipped and named in the log, never a stopped migration. On a fresh database there is
| no company yet, so it does nothing.
*/
return new class extends Migration
{
    public function up(): void
    {
        $tenants = DB::table('tenants')->whereNotExists(fn ($q) => $q->from('taxes')->whereColumn('taxes.tenant_id', 'tenants.id'))
            ->orderBy('id')->pluck('id');

        foreach ($tenants as $tenantId) {
            $accounts = DB::table('accounts')->where('tenant_id', $tenantId)->whereIn('system_key', ['vat_output', 'vat_input'])->count();
            if ($accounts !== 2) {
                Log::warning('PK-06 default taxes: skipped a company without its vat_output and vat_input accounts.', ['tenant_id' => $tenantId]);

                continue;
            }
            $ownerId = DB::table('users')->where('tenant_id', $tenantId)->where('is_owner', true)->value('id');
            if ($ownerId === null) {
                Log::warning('PK-06 default taxes: skipped a company without an owner.', ['tenant_id' => $tenantId]);

                continue;
            }

            app(TenantContext::class)->run($tenantId, fn () => DB::transaction(function () use ($tenantId, $ownerId) {
                app(DefaultTaxes::class)(Tenant::query()->whereKey($tenantId)->sole(), User::query()->whereKey($ownerId)->sole());
            }));
        }
    }

    /** Nothing: rolling back the taxes table's migration drops the rows; history is never deleted on its own. */
    public function down(): void {}
};
