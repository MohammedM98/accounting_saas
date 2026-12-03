<?php

namespace Tests\Arch\fixtures\policy\Modules\Trade\Http\Controllers;

use App\Http\Controllers\Controller;

// SB-02: index authorizes first; store authorizes after other work and show never does.
class InvoiceController extends Controller
{
    public function index(): string
    {
        $this->authorize('viewAny', self::class);

        return 'list';
    }

    public function store(): string
    {
        $made = 'invoice';
        $this->authorize('create', self::class);

        return $made;
    }

    public function show(): string
    {
        return 'invoice';
    }
}
