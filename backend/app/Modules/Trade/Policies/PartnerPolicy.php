<?php

namespace App\Modules\Trade\Policies;

use App\Modules\Core\Models\User;
use App\Modules\Core\Policies\Policy;
use App\Modules\Trade\Models\Partner;

/** The parties of S3-01 and S3-02: read on partners.view (every role's pickers, screens S3 point 1), written on partners.manage. */
final class PartnerPolicy extends Policy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'partners.view');
    }

    public function view(User $user, Partner $partner): bool
    {
        return $this->allows($user, 'partners.view');
    }

    public function manage(User $user, ?Partner $partner = null): bool
    {
        return $this->allows($user, 'partners.manage');
    }
}
