<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListAccountsRequest;
use App\Modules\Accounting\Http\Resources\AccountResource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Queries\AccountTree;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The chart of accounts of S2-01 and S2-02. The list answers accounts.view and the pickers' abilities;
 * one account answers accounts.view. Another company's account is a 404 (route binding in the company).
 */
final class AccountController extends Controller
{
    public function index(ListAccountsRequest $request, AccountTree $tree): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Account::class);

        $page = $tree->page($request->validated());

        return AccountResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), 'currency_code' => $request->currencyCode()]]);
    }

    public function show(Account $account): AccountResource
    {
        $this->authorize('view', $account);

        return new AccountResource($account->load('parent', 'currency')->loadCount('children'));
    }
}
