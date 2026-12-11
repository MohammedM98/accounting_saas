<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Resources\AccountDeletedResource;
use App\Modules\Trade\Http\Requests\ListCashAccountsRequest;
use App\Modules\Trade\Http\Requests\SaveCashAccountRequest;
use App\Modules\Trade\Http\Resources\CashAccountResource;
use App\Modules\Trade\Models\CashAccount;
use App\Modules\Trade\Queries\CashAccountList;
use App\Modules\Trade\Queries\PartnerBalances;
use App\Modules\Trade\Services\CashAccountService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The cash boxes and banks of S3-04: the list for cash-accounts.manage and the voucher and cheque
 * pickers (the balances and the strip for cash-accounts.manage only), the writes on
 * cash-accounts.manage; each write answers the cash account with its balance and in_use. Another
 * company's cash account is a 404 (route binding in the company).
 */
final class CashAccountController extends Controller
{
    public function index(ListCashAccountsRequest $request, CashAccountList $list): AnonymousResourceCollection
    {
        $this->authorize('viewAny', CashAccount::class);
        $filters = $request->filters();
        $page = $list->page($filters);

        return CashAccountResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), 'currency_code' => $list->currencyCode(),
            ...($filters['include_balance'] ? ['stats' => $list->stats($filters)] : [])]]);
    }

    public function store(SaveCashAccountRequest $request, CashAccountService $boxes, CashAccountList $list): CashAccountResource
    {
        $this->authorize('manage', CashAccount::class);

        return $this->answer($boxes->create($request->validated()), $list);
    }

    public function update(SaveCashAccountRequest $request, CashAccount $cashAccount, CashAccountService $boxes, CashAccountList $list): CashAccountResource
    {
        $this->authorize('manage', $cashAccount);

        return $this->answer($boxes->update($cashAccount, $request->validated()), $list);
    }

    public function deactivate(CashAccount $cashAccount, CashAccountService $boxes, CashAccountList $list): CashAccountResource
    {
        $this->authorize('manage', $cashAccount);

        return $this->answer($boxes->deactivate($cashAccount), $list);
    }

    public function activate(CashAccount $cashAccount, CashAccountService $boxes, CashAccountList $list): CashAccountResource
    {
        $this->authorize('manage', $cashAccount);

        return $this->answer($boxes->activate($cashAccount), $list);
    }

    public function destroy(CashAccount $cashAccount, CashAccountService $boxes): AccountDeletedResource
    {
        $this->authorize('manage', $cashAccount);
        $boxes->delete($cashAccount);

        return new AccountDeletedResource(null);
    }

    private function answer(CashAccount $box, CashAccountList $list): CashAccountResource
    {
        $list->decorate([$box], PartnerBalances::today());

        return new CashAccountResource($box);
    }
}
