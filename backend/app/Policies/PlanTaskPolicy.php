<?php

namespace App\Policies;

use App\Models\PlanTask;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class PlanTaskPolicy
{
    /**
     * Адміністратор править усе; працівник — лише власні задачі в проекті,
     * де він досі учасник.
     */
    public function update(User $user, PlanTask $task): Response
    {
        return $task->isEditableBy($user)
            ? Response::allow()
            : Response::deny('Редагувати можна лише власні задачі.');
    }
}
