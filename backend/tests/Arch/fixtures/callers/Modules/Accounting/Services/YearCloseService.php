<?php

namespace Tests\Arch\fixtures\callers\Modules\Accounting\Services;

use App\Modules\Accounting\Services\PostingService;

class YearCloseService
{
    public function close(PostingService $posting): void
    {
        $posting->postClosing(...$this->args());
        $posting->reverseForDocument(...$this->args());
    }

    /** @return list<mixed> */
    private function args(): array
    {
        return [];
    }
}
