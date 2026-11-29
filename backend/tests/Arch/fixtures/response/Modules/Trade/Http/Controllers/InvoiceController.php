<?php

namespace Tests\Arch\fixtures\response\Modules\Trade\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Tests\Arch\fixtures\response\Modules\Trade\Http\Resources\InvoiceResource;
use Tests\Arch\fixtures\tenancy\Modules\Trade\Models\Invoice;

class InvoiceController
{
    public function __construct() {}

    public function show(): InvoiceResource
    {
        return new InvoiceResource(null);
    }

    public function index(): AnonymousResourceCollection
    {
        return InvoiceResource::collection([]);
    }

    public function destroy(): Response
    {
        return response()->noContent();
    }

    public function model(): Invoice
    {
        return new Invoice;
    }

    public function collection(): Collection
    {
        return new Collection;
    }

    public function totals(): array
    {
        return [];
    }

    public function json(): JsonResponse
    {
        return response()->json(['id' => 1]);
    }

    public function untyped()
    {
        return response(new Invoice);
    }

    public function maybe(): ?InvoiceResource
    {
        return null;
    }

    public function __invoke(): array
    {
        return [];
    }

    protected function helper(): array
    {
        return [];
    }
}
