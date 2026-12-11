<?php

namespace Tests\Arch\fixtures\callers\Modules\Reports\Services;

use App\Modules\Accounting\Services\PostingService;
use App\Modules\Accounting\Support\JournalWriteGuard;

class Shortcut
{
    /** A comment that says postClosing and reverseForDocument does not count. */
    public function run(PostingService $posting): void
    {
        $close = $posting->postClosing(...);
        call_user_func([$posting, 'reverseForDocument']);
        PostingService::postClosing();
        app()->call(PostingService::class.'@postClosing');
        JournalWriteGuard::run(fn () => null);
        call_user_func([JournalWriteGuard::class, 'run'], fn () => null);
        JournalWriteGuard::isOpen();
    }

    public function &postClosing(): array
    {
        return [];
    }
}
