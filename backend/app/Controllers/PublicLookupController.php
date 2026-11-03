<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\LookupRepository;

final class PublicLookupController
{
    private LookupRepository $lookups;

    public function __construct()
    {
        $this->lookups = new LookupRepository();
    }

    public function barangays(Request $request): never
    {
        Response::json($this->lookups->activeBarangays());
    }

    public function categories(Request $request): never
    {
        Response::json($this->lookups->activeCategories());
    }
}
