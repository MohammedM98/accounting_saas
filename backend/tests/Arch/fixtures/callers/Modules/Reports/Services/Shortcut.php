<?php

namespace Tests\Arch\fixtures\callers\Modules\Reports\Services;

use App\Modules\Accounting\Services\PostingService;

class Shortcut
{
    /** A comment that says postClosing and reverseForDocument does not count. */
    public function run(PostingService $posting): void
    {
        $close = $posting->postClosing(...);
        call_user_func([$posting, 'reverseForDocument']);
        PostingService::postClosing();
    }

    public function postClosing(): void {}
}
