<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Http\Requests\LatestRateRequest;
use App\Modules\Accounting\Http\Requests\ListExchangeRatesRequest;
use App\Modules\Accounting\Http\Requests\StoreExchangeRateRequest;
use App\Modules\Accounting\Http\Requests\UpdateExchangeRateRequest;
use App\Modules\Accounting\Http\Resources\ExchangeRateDeletedResource;
use App\Modules\Accounting\Http\Resources\ExchangeRateResource;
use App\Modules\Accounting\Http\Resources\LatestRateResource;
use App\Modules\Accounting\Models\ExchangeRate;
use App\Modules\Accounting\Services\ExchangeRateService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The exchange rates of S2-03 on currencies.manage, and the latest rate of a date for the document
 * forms. Another company's rate is a 404 (route binding in the company).
 */
final class ExchangeRateController extends Controller
{
    public function index(ListExchangeRatesRequest $request, ExchangeRateService $rates): AnonymousResourceCollection
    {
        $this->authorize('manage', ExchangeRate::class);

        $page = $rates->list((int) $request->validated('filter.currency_id'), $request->validated());

        return ExchangeRateResource::collection($page->items())
            ->additional(['meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]]);
    }

    public function latest(LatestRateRequest $request, ExchangeRateService $rates): LatestRateResource
    {
        $this->authorize('latest', ExchangeRate::class);

        return new LatestRateResource($rates->latestOn($request->currency(), (string) $request->validated('date')));
    }

    public function store(StoreExchangeRateRequest $request, ExchangeRateService $rates): ExchangeRateResource
    {
        $this->authorize('manage', ExchangeRate::class);

        return new ExchangeRateResource($rates->create($request->validated(), $request->author()));
    }

    public function update(UpdateExchangeRateRequest $request, ExchangeRate $exchangeRate, ExchangeRateService $rates): ExchangeRateResource
    {
        $this->authorize('manage', $exchangeRate);

        return new ExchangeRateResource($rates->update($exchangeRate, $request->validated()));
    }

    public function destroy(ExchangeRate $exchangeRate, ExchangeRateService $rates): ExchangeRateDeletedResource
    {
        $this->authorize('manage', $exchangeRate);
        $rates->delete($exchangeRate);

        return new ExchangeRateDeletedResource(null);
    }
}
