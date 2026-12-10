<?php

// Console commands and schedules. Packages add theirs here (for example books:check in PK-05).

use App\Modules\Platform\Jobs\ExpireSubscriptions;
use Illuminate\Support\Facades\Schedule;

// PK-10: a trial or a paid period past its end becomes expired (V-33 already refuses its writes before).
Schedule::job(new ExpireSubscriptions)->hourly();
