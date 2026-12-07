<?php

namespace App\Support;

/**
 * The plan's limits (V-32, plans.max_users and max_branches; rules section 7, point 16). No company
 * has a plan until PK-10, so nothing is limited yet; UserService and BranchService already ask,
 * under their lock on the company's users or branches.
 */
class PlanLimits
{
    // shortcut: no limit until PK-10 adds plans and subscriptions; then 409 plan_limit_reached past max_users.
    public function assertCanAddUser(): void {}

    // shortcut: no limit until PK-10; then 409 plan_limit_reached past max_branches active branches.
    public function assertCanAddBranch(): void {}
}
