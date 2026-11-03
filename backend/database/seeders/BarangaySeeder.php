<?php

namespace Database\Seeders;

use App\Models\Barangay;
use Illuminate\Database\Seeder;

/**
 * Barangays of the Municipality of Bongabong, Oriental Mindoro.
 * SUBJECT TO LGU CONFIRMATION against the official PSA/LGU list.
 *
 * Uses firstOrCreate keyed on the name: missing barangays are added, and
 * existing rows (including any status an administrator has changed) are
 * left untouched.
 */
class BarangaySeeder extends Seeder
{
    public const BARANGAYS = [
        'Anilao', 'Aplaya', 'Bagumbayan I', 'Bagumbayan II', 'Batangan',
        'Bukal', 'Camantigue', 'Carmundo', 'Cawayan', 'Dayhagan',
        'Formon', 'Hagan', 'Hagupit', 'Ipil', 'Kaligtasan',
        'Labasan', 'Labonan', 'Libertad', 'Lisap', 'Luna',
        'Malitbog', 'Mapang', 'Masaguisi', 'Mina de Oro', 'Morente',
        'Ogbot', 'Orconuma', 'Poblacion', 'Polusahi', 'Sagana',
        'San Isidro', 'San Jose', 'San Juan', 'Santa Cruz', 'Sigange',
        'Tawas',
    ];

    public function run(): void
    {
        foreach (self::BARANGAYS as $name) {
            Barangay::firstOrCreate(['barangay_name' => $name]);
        }
    }
}
