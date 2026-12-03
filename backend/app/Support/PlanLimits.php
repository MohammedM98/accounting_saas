<?php

namespace App\Support;

/**
 * The plan's limits (V-32, plans.max_users and max_branches). No company has a plan until PK-10, so
 * nothing is limited yet; UserService already asks, under its lock on the company's users.
 */
class PlanLimits
{
    // shortcut: no limit until PK-10 adds plans and subscriptions; then 409 plan_limit_reached past max_users.
    public function assertCanAddUser(): void {}
}
