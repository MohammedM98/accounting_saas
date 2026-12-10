<?php

// Console commands and schedules. Packages add theirs here (for example books:check in PK-05).

use App\Modules\Platform\Jobs\ExpireSubscriptions;
use Illuminate\Support\Facades\Schedule;

// PK-10: a trial or a paid period past its end becomes expired (V-33 already refuses its writes before).
Schedule::job(new ExpireSubscriptions)->hourly();

// PK-05: the invariants of rules section 5 for every company, every night (docs/tests.md section 6), at
// 03:30 because 02:30 does not exist on the night Palestine moves its clocks forward; the alert to the
// owner is wired in PK-12.
Schedule::command('books:check')->dailyAt('03:30')->timezone('Asia/Hebron')->withoutOverlapping()->onOneServer();
