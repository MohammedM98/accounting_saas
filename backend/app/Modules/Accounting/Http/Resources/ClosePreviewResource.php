<?php

namespace App\Modules\Accounting\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The year-close preview of S2-04 (screens S2, S2-04 API part), as YearCloseService::preview answers it:
 * all_periods_locked, open_periods, earlier_open_year, trial_balance_difference, net_result, lines_count, can_close.
 */
final class ClosePreviewResource extends JsonResource {}
