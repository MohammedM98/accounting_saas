<?php

namespace Tests\Arch\fixtures\input\Modules\Trade\Http\Controllers;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Request as Input;
use Illuminate\Support\Facades\Request as RequestFacade;
use Tests\Arch\fixtures\input\Modules\Trade\Http\Requests\StoreInvoiceRequest;

class InvoiceController
{
    public function store(StoreInvoiceRequest $request): void
    {
        $request->validated();
        $request->input('partner_id');
    }

    public function update(Request $request, int $id): void {}

    public function approve(int $id, Input $input): void {}

    public function index(): void
    {
        request('page');
        RequestFacade::input('page');
    }

    public function show(StoreInvoiceRequest $request): void
    {
        $request->all();
        $request->input();
        request()->all();
        $request->except('tenant_id');
    }

    public function destroy(FormRequest $request): void
    {
        \Request::all();
    }

    public function export(StoreInvoiceRequest $data): void
    {
        $data->all();
        $data->request->except('tenant_id');
    }
}
