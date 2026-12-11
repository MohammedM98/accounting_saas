<?php

namespace App\Modules\Accounting\Queries;

use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Settings\SettingKeys;
use App\Support\ReferenceGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The taxes as S3-03 and the tax pickers read them (docs/packages/PK-06.md section 1): a page by
 * code, name or rate, filtered by status and searched by code or name, each with its two accounts
 * and is_default_sales and is_default_purchase from S1-12's settings, read once for the page.
 */
final class TaxList
{
    /**
     * @param  array<string, mixed>  $query  ListTaxesRequest's validated parameters: page, per_page, sort, search, filter[is_active]
     * @return LengthAwarePaginator<int, Tax>
     */
    public function page(array $query): LengthAwarePaginator
    {
        $sort = (string) ($query['sort'] ?? 'code');
        $search = (string) ($query['search'] ?? '');
        $active = ((array) ($query['filter'] ?? []))['is_active'] ?? null;

        $page = Tax::query()
            ->when($active !== null, fn (Builder $taxes) => $taxes->where('is_active', $active === '1'))
            ->when($search !== '', function (Builder $taxes) use ($search): void {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $taxes->where(fn (Builder $match) => $match->where('code', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id')
            ->paginate(perPage: (int) ($query['per_page'] ?? 100), page: (int) ($query['page'] ?? 1));
        self::markDefaults($page->getCollection());

        return $page;
    }

    /**
     * Sets is_default_sales, is_default_purchase and in_use on each tax (never saved: the resource reads them) and loads its
     * accounts, with one read of the settings and one reference pass for all of them.
     *
     * @param  iterable<Tax>  $taxes
     */
    public static function markDefaults(iterable $taxes): void
    {
        $taxes = new Collection(array_values([...$taxes]));
        $taxes->loadMissing(['salesAccount', 'purchaseAccount']);
        $defaults = TenantSetting::query()->whereIn('key', SettingKeys::TAX_KEYS)->pluck('value', 'key');
        $used = app(ReferenceGuard::class)->usedKeys($taxes->all());
        foreach ($taxes as $tax) {
            $tax->setAttribute('in_use', in_array($tax->id, $used, true));
            $tax->setAttribute('is_default_sales', $defaults->get('default_sales_tax_id') === $tax->id);
            $tax->setAttribute('is_default_purchase', $defaults->get('default_purchase_tax_id') === $tax->id);
        }
    }
}
