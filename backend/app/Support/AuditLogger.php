<?php

namespace App\Support;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Platform\Models\Plan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * The one writer of the audit log (R-11, SB-11, docs/packages/PK-03.md section 1). Writes one
 * audit_logs row on the caller's connection, so inside the caller's transaction: a rolled-back action
 * leaves no row. The row is written as its company (TenantContext::run), so a sign-in, which runs with
 * no company, writes its company's row; a row with no company goes through writeWithoutCompany().
 */
final class AuditLogger
{
    /** Never written to the log, in either value set. */
    public const SECRETS = ['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * One row about $record: its company from the record (or the Tenant itself; none for a Plan), else the current one.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public function log(string $event, ?Model $record, ?array $old, ?array $new): AuditLog
    {
        $tenantId = match (true) {
            $record instanceof Tenant => $record->id,
            // A plan is the platform's, whatever company context a caller runs in.
            $record instanceof Plan => null,
            $record?->getAttribute('tenant_id') !== null => (int) $record->getAttribute('tenant_id'),
            default => $this->context->has() ? $this->context->id() : null,
        };

        return $this->write($tenantId, $this->routeUser(), $event, $record, $old, $new);
    }

    /**
     * A platform row (tenant_id NULL) about $record, whatever its company: the platform owner's action
     * on a company, or the hourly job's. Its user is the route's platform owner, else none (PK-10).
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public function platformEvent(string $event, Model $record, ?array $old, ?array $new): AuditLog
    {
        return $this->write(null, $this->routeUser(), $event, $record, $old, $new);
    }

    /**
     * A security event (login, login_failed, logout, updated with an action) about $user; null for a
     * failed sign-in of an unknown email. The row's user is who acts: the route's signed-in user (the
     * owner resetting another user's two-factor), else $user (a sign-in, on a public route).
     *
     * @param  array<string, mixed>  $values  the new values, such as ['action' => 'password_changed'] or the email tried
     */
    public function securityEvent(string $event, ?User $user, array $values = []): AuditLog
    {
        // The user's company, never the current one: the platform owner and an unknown email have none.
        return $this->write($user?->tenant_id, $this->routeUser() ?? $user, $event, $user, null, $values === [] ? null : $values);
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    private function write(?int $tenantId, ?User $user, string $event, ?Model $record, ?array $old, ?array $new): AuditLog
    {
        $request = request();
        // The console and a queued job have no route: no IP, no user agent. A job run on the sync queue or
        // Artisan::call inside a request still sees the request's route, and takes its IP and user agent.
        $http = $request->route() !== null;
        $agent = $http ? $request->userAgent() : null;

        $attributes = [
            // The (tenant_id, user_id) key names a user of the row's own company only.
            'user_id' => $user !== null && $user->tenant_id === $tenantId ? $user->id : null,
            'event' => $event,
            'auditable_type' => $record?->getTable(),
            'auditable_id' => $record?->getKey(),
            'old_values' => self::withoutSecrets($old),
            'new_values' => self::withoutSecrets($new),
            'ip_address' => $http ? $request->ip() : null,
            'user_agent' => $agent === null ? null : mb_substr($agent, 0, 255),
        ];

        if ($tenantId !== null) {
            return $this->context->run($tenantId, fn (): AuditLog => AuditLog::create($attributes));
        }

        // A row with no company is written as no company, even inside a company's context (a platform
        // owner's action on a company, PK-10), so the log never refuses the action it records.
        $before = $this->context->has() ? $this->context->id() : null;
        $this->context->clear();
        try {
            return AuditLog::writeWithoutCompany($attributes);
        } finally {
            if ($before !== null) {
                $this->context->set($before);
            }
        }
    }

    /**
     * The user the route's auth:sanctum signed in, only if that guard has already resolved one: asking
     * it would read the web guard's session, which a public route (registration, sign-in) does not check.
     */
    private function routeUser(): ?User
    {
        $guard = Auth::guard('sanctum');
        $user = $guard->hasUser() ? $guard->user() : null;

        return $user instanceof User ? $user : null;
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private static function withoutSecrets(?array $values): ?array
    {
        return $values === null ? null : array_diff_key($values, array_flip(self::SECRETS));
    }
}
