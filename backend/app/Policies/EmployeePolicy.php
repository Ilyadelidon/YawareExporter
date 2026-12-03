<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;

class EmployeePolicy
{
    /**
     * Дані робочого дня працівника (активності, офлайн-розбір): адміністратор
     * бачить будь-кого, працівник — лише себе.
     */
    public function viewActivity(User $user, Employee $employee): bool
    {
        return $user->isAdmin() || $employee->user_id === $user->id;
    }
}
