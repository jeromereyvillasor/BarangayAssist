<?php

namespace App\Policies;

use App\Policies\Concerns\AdministratorOnly;

/** Configuration access for RoutingDestination records: LGU Administrators only. */
class RoutingDestinationPolicy
{
    use AdministratorOnly;
}
