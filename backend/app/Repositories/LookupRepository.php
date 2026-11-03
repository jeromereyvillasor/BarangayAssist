<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;

/**
 * Read-only access to active configuration records that public forms need.
 */
final class LookupRepository
{
    /** @return array<int, array{barangay_id: int, barangay_name: string}> */
    public function activeBarangays(): array
    {
        return Database::connection()
            ->query("SELECT barangay_id, barangay_name FROM barangays WHERE status = 'active' ORDER BY barangay_name")
            ->fetchAll();
    }

    /** @return array<int, array{category_id: int, category_name: string, description: ?string}> */
    public function activeCategories(): array
    {
        return Database::connection()
            ->query("SELECT category_id, category_name, description FROM concern_categories WHERE status = 'active' ORDER BY category_name")
            ->fetchAll();
    }
}
