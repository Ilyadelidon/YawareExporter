<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\User;

class ReportPolicy
{
    /** Адміністратор бачить усі звіти, працівник — лише свої. */
    public function view(User $user, Report $report): bool
    {
        return $report->isVisibleTo($user);
    }
}
