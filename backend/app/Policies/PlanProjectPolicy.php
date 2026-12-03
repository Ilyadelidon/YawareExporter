<?php

namespace App\Policies;

use App\Models\PlanProject;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class PlanProjectPolicy
{
    /**
     * Учасник проекту бачить його і може додавати в нього власні задачі та
     * розділи; адміністратор — будь-який проект.
     */
    public function view(User $user, PlanProject $project): Response
    {
        return $project->isVisibleTo($user)
            ? Response::allow()
            : Response::deny('Ви не учасник цього проекту.');
    }
}
