<?php

namespace Tests\Arch\fixtures\callers\Modules\Trade\Services;

use App\Modules\Accounting\Services\PostingService;

class ReturnPoster
{
    public function undo(PostingService $posting): void
    {
        $posting->reverseForDocument(...$this->args());
        $posting?->postClosing(...$this->args());
    }

    /** @return list<mixed> */
    private function args(): array
    {
        return [];
    }
}
