<?php

namespace App\Policies;

use App\Policies\Concerns\AdministratorOnly;

/** Configuration access for Office records: LGU Administrators only. */
class OfficePolicy
{
    use AdministratorOnly;
}
