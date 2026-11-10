<?php

namespace App\Policies;

use App\Policies\Concerns\AdministratorOnly;

/** Configuration access for Barangay records: LGU Administrators only. */
class BarangayPolicy
{
    use AdministratorOnly;
}
