<?php

namespace App\Policies;

use App\Policies\Concerns\AdministratorOnly;

/** Configuration access for ConcernCategory records: LGU Administrators only. */
class ConcernCategoryPolicy
{
    use AdministratorOnly;
}
