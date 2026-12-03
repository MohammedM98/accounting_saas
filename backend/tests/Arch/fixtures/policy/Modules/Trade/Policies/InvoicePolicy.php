<?php

namespace Tests\Arch\fixtures\policy\Modules\Trade\Policies;

use App\Modules\Core\Models\User;

// SB-02: each check below names a role instead of an ability; PolicyTest must find every one.
class InvoicePolicy
{
    public function approve(User $user): bool
    {
        return $user->role?->key === 'owner';
    }

    public function post(User $user): bool
    {
        return in_array($user->role_id, [1, 2], true) || $user->hasAbility('journal.post');
    }

    public function view(User $user, string $key): bool
    {
        return $key !== 'viewer' && $user->hasAbility('invoices.view') && ! in_array('data_entry', [$key], true);
    }

    public function create(User $user): bool
    {
        return $user->hasAbility('invoices.create'); // names no role: 'owner' in a comment does not count
    }
}
