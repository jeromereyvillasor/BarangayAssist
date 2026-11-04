<?php

namespace App\Policies;

use App\Policies\Concerns\AdministratorOnly;

/** Configuration access for Personnel records: LGU Administrators only. */
class PersonnelPolicy
{
    use AdministratorOnly;
}
