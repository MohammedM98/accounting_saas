<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\ListCurrenciesRequest;
use App\Modules\Accounting\Http\Requests\StoreCurrencyRequest;
use App\Modules\Accounting\Http\Requests\UpdateCurrencyRequest;
use App\Modules\Accounting\Http\Resources\CurrencyResource;
use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Services\CurrencyService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The currencies of S2-03: every user of the company lists them, currencies.manage writes them.
 * Another company's currency is a 404 (route binding in the company).
 */
final class CurrencyController extends Controller
{
    public function index(ListCurrenciesRequest $request, CurrencyService $currencies): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Currency::class);

        $page = $currencies->list($request->validated());

        return CurrencyResource::collection($page->items())
            ->additional(['meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function store(StoreCurrencyRequest $request, CurrencyService $currencies): CurrencyResource
    {
        $this->authorize('manage', Currency::class);

        return new CurrencyResource($currencies->create($request->validated()));
    }

    public function update(UpdateCurrencyRequest $request, Currency $currency, CurrencyService $currencies): CurrencyResource
    {
        $this->authorize('manage', $currency);

        return new CurrencyResource($currencies->update($currency, $request->validated()));
    }

    public function deactivate(Currency $currency, CurrencyService $currencies): CurrencyResource
    {
        $this->authorize('manage', $currency);

        return new CurrencyResource($currencies->deactivate($currency));
    }

    public function activate(Currency $currency, CurrencyService $currencies): CurrencyResource
    {
        $this->authorize('manage', $currency);

        return new CurrencyResource($currencies->activate($currency));
    }
}
