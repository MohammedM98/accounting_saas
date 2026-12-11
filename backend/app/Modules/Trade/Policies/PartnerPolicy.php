<?php

namespace App\Modules\Trade\Policies;

use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;
use App\Modules\Trade\Models\Partner;

/** The parties of S3-01 and S3-02: every write needs partners.manage (the reads come with PK-06-P3-04). */
final class PartnerPolicy extends Policy
{
    public function manage(User $user, ?Partner $partner = null): bool
    {
        return $this->allows($user, 'partners.manage');
    }
}
