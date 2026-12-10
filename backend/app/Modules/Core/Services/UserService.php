<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\User;
use App\Modules\Core\Notifications\VerifyEmail;
use App\Support\AuditLogger;
use App\Support\Exceptions\ApiException;
use App\Support\PlanLimits;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The users of the current company (S1-08, S1-09). Every write is one transaction that first locks
 * the company's users (SELECT … FOR UPDATE; a write that may add an active user takes the company's
 * tenants row FOR SHARE before them, through PlanLimits, decision 100), then checks V-32: the registering owner (is_owner)
 * keeps the role owner and stays active, an active owner always remains, and the plan allows one more
 * user (PlanLimits). A new password or a switch-off ends that user's sessions (SB-07).
 */
final class UserService
{
    public function __construct(private readonly PlanLimits $limits, private readonly SessionTerminator $sessions, private readonly AuditLogger $audit, private readonly PasswordResetService $resets) {}

    /**
     * A page of the company's users. $namesOnly (audit.view without users.manage) searches the name alone.
     *
     * @param  array{page?: int, per_page?: int, sort?: string, search?: string, filter?: array{role_id?: int, is_active?: bool|int|string}}  $query
     * @return LengthAwarePaginator<int, User>
     */
    public function list(array $query, bool $namesOnly): LengthAwarePaginator
    {
        $sort = $query['sort'] ?? 'name';
        $search = isset($query['search']) ? '%'.addcslashes($query['search'], '\\%_').'%' : null;

        return User::query()
            ->when(! $namesOnly, fn ($users) => $users->with(['role', 'branch']))
            ->when(isset($query['filter']['role_id']), fn ($users) => $users->where('role_id', $query['filter']['role_id'] ?? null))
            ->when(isset($query['filter']['is_active']), fn ($users) => $users->where('is_active', (bool) ($query['filter']['is_active'] ?? null)))
            ->when($search !== null, fn ($users) => $users->where(fn ($match) => $match->where('name', 'like', $search)
                ->when(! $namesOnly, fn ($match) => $match->orWhere('email', 'like', $search))))
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')->orderBy('id')
            ->paginate(perPage: $query['per_page'] ?? 25, page: $query['page'] ?? 1);
    }

    /** @param  array<string, mixed>  $data  name, email, phone, role_id, branch_id, password */
    public function create(array $data): User
    {
        return $this->write(function () use ($data): User {
            $this->limits->lockCompany(); // the company's row first, then its users, then the count (decision 100)
            $this->lockUsers();
            $this->limits->assertCanAddUser();
            $user = new User($data);
            $user->is_active = true; // the column's default, set so the answer carries it
            $this->lockBranch($user);
            $user->save();

            return $user;
        });
    }

    /** @param  array<string, mixed>  $data  as create; a password only when it is to change */
    public function update(User $user, array $data): User
    {
        $newEmail = false;
        $user = $this->write(function () use ($user, $data, &$newEmail): User {
            $locked = $this->lockUsers();
            $user->refresh()->fill(array_filter($data, fn ($value, $key) => $key !== 'password' || $value !== null, ARRAY_FILTER_USE_BOTH));
            if ($newEmail = $user->isDirty('email')) {
                $user->email_verified_at = null; // the new address has not been verified
            }
            $this->lockBranch($user);
            $this->assertOwnerStays($user, $locked);
            $newPassword = $user->isDirty('password');
            if ($user->isDirty(['email', 'password'])) {
                // A link waiting was sent to the stored address: it ends, or it would outlive the change (SB-07).
                $this->resets->forget($user->fresh() ?? $user);
            }
            $user->save();

            if ($newPassword) {
                // Audited leaves the password out; the change is its own action and row (SB-11).
                $this->audit->securityEvent('updated', $user, ['action' => 'password_changed']);
                $this->sessions->endAll($user); // never the caller's own row (decision 62)
            }

            return $user;
        });
        if ($newEmail) {
            // After the commit, as registration: a failure to queue is reported; the user can ask again.
            rescue(fn () => $user->notify(new VerifyEmail));
        }

        return $user;
    }

    public function deactivate(User $user): User
    {
        return $this->write(function () use ($user): User {
            $locked = $this->lockUsers();
            if (! $user->refresh()->is_active) {
                return $user;
            }
            $user->is_active = false;
            $this->assertOwnerStays($user, $locked);
            $user->save();
            $this->sessions->endAll($user); // also replaces the remember token, so switching back on revives no cookie

            return $user;
        });
    }

    public function activate(User $user): User
    {
        return $this->write(function () use ($user): User {
            $this->limits->lockCompany(); // the company's row first, then its users, then the count (decision 100)
            $this->lockUsers();
            if ($user->refresh()->is_active) {
                return $user;
            }
            $this->limits->assertCanAddUser();
            $user->is_active = true;
            $user->save();

            return $user;
        });
    }

    /**
     * For a user who lost their phone: two-factor is off until they turn it on again, and every
     * session ends, since the lost phone may hold one.
     */
    public function resetTwoFactor(User $user): User
    {
        if (Auth::guard('web')->id() === $user->id) {
            throw new ApiException('forbidden', 403); // the own two-factor is turned off in «حسابي» (decision 62)
        }

        return $this->write(function () use ($user): User {
            $this->lockUsers();
            $wasOn = $user->refresh()->two_factor_confirmed_at !== null;
            $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
            if ($wasOn) {
                $this->audit->securityEvent('updated', $user, ['action' => 'two_factor_off']); // the save itself writes no row
            }
            $this->sessions->endAll($user);

            return $user;
        });
    }

    /**
     * A new branch of $user still exists and is active, and stays so until the transaction ends: the
     * form checked it before BranchService could switch it off or delete it (locked there too).
     * The branch the user already has is kept even switched off (decision 59).
     */
    private function lockBranch(User $user): void
    {
        if ($user->branch_id === null || ! $user->isDirty('branch_id')) {
            return;
        }
        if (Branch::query()->whereKey($user->branch_id)->where('is_active', true)->lockForUpdate()->first(['id']) === null) {
            throw new ApiException('validation_failed', 422, ['branch_id' => [__('errors.validation_failed', [], 'ar')]]);
        }
    }

    /**
     * Runs $write in one transaction and answers the user with its role and branch. Two writes with
     * one new email at once both pass the form's check; the unique key refuses one: email_taken.
     *
     * @param  Closure(): User  $write
     */
    private function write(Closure $write): User
    {
        try {
            return DB::transaction($write)->load(['role', 'branch']);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'users_email_unique')) {
                throw $e;
            }
            throw new ApiException('email_taken', 422, ['email' => [__('errors.email_taken', [], 'ar')]]);
        }
    }

    /**
     * The company's users, locked until the transaction ends, so two writes check V-32 (and PK-10's
     * count of active users) one after the other.
     *
     * @return Collection<int, User>
     */
    private function lockUsers(): Collection
    {
        return User::query()->lockForUpdate()->get(['id', 'role_id', 'is_active']);
    }

    /**
     * V-32: the registering owner keeps the role owner, stays active and keeps their email and
     * password from other users, and once $user is saved the
     * company still has an active user with the role owner.
     *
     * @param  Collection<int, User>  $locked
     */
    private function assertOwnerStays(User $user, Collection $locked): void
    {
        $owner = (int) Role::query()->where('key', 'owner')->value('id');
        $owners = $locked->filter(fn (User $row) => $row->id === $user->id
            ? $user->is_active && (int) $user->role_id === $owner
            : $row->is_active && (int) $row->role_id === $owner);

        // Nor does another user change their email or password (decision 51): that would hand them the
        // founder's sign-in and password reset. The owner changes their own on their own row.
        $takeover = $user->isDirty(['email', 'password']) && Auth::guard('web')->id() !== $user->id;
        if (($user->is_owner && ($user->isDirty(['role_id', 'is_active']) || $takeover)) || $owners->isEmpty()) {
            throw new ApiException('last_owner', 409);
        }
    }
}
