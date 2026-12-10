<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListAccountsRequest;
use App\Modules\Accounting\Http\Requests\StoreAccountRequest;
use App\Modules\Accounting\Http\Requests\UpdateAccountRequest;
use App\Modules\Accounting\Http\Resources\AccountDeletedResource;
use App\Modules\Accounting\Http\Resources\AccountResource;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Queries\AccountPostings;
use App\Modules\Accounting\Queries\AccountTree;
use App\Modules\Accounting\Services\AccountService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The chart of accounts of S2-01 and S2-02. The list answers accounts.view and the pickers' abilities;
 * one account answers accounts.view; the writes need accounts.manage and answer the account as the
 * show route does. Another company's account is a 404 (route binding in the company).
 */
final class AccountController extends Controller
{
    public function __construct(private readonly AccountPostings $postings) {}

    public function index(ListAccountsRequest $request, AccountTree $tree): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Account::class);

        $page = $tree->page($request->validated(), $request->balanceDate());

        return AccountResource::collection($page->items())->additional(['meta' => ['page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(), 'currency_code' => $request->currencyCode()]]);
    }

    public function show(Account $account): AccountResource
    {
        $this->authorize('view', $account);

        return $this->answer($account);
    }

    public function store(StoreAccountRequest $request, AccountService $accounts): AccountResource
    {
        $this->authorize('manage', Account::class);

        return $this->answer($accounts->create($request->validated()));
    }

    public function update(UpdateAccountRequest $request, Account $account, AccountService $accounts): AccountResource
    {
        $this->authorize('manage', $account);

        return $this->answer($accounts->update($account, $request->validated()));
    }

    public function deactivate(Account $account, AccountService $accounts): AccountResource
    {
        $this->authorize('manage', $account);

        return $this->answer($accounts->deactivate($account));
    }

    public function activate(Account $account, AccountService $accounts): AccountResource
    {
        $this->authorize('manage', $account);

        return $this->answer($accounts->activate($account));
    }

    public function destroy(Account $account, AccountService $accounts): AccountDeletedResource
    {
        $this->authorize('manage', $account);
        $accounts->delete($account);

        return new AccountDeletedResource(null);
    }

    /** The account as GET /api/v1/accounts/{id} answers it, with has_postings (201 when it was just created). */
    private function answer(Account $account): AccountResource
    {
        $account->load('parent', 'currency')->loadCount('children')
            ->setAttribute('has_postings', $this->postings->has($account));

        return new AccountResource($account);
    }
}
