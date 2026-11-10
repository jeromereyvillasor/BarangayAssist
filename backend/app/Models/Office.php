<?php

namespace App\Models;

use Database\Factories\OfficeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An office or operational group. barangay_id is NULL for municipal-level offices. */
#[Table('offices', key: 'office_id')]
#[Fillable(['barangay_id', 'office_name', 'description', 'status'])]
class Office extends Model
{
    /** @use HasFactory<OfficeFactory> */
    use HasFactory;

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class, 'barangay_id');
    }

    /** @return HasMany<Personnel, $this> */
    public function personnel(): HasMany
    {
        return $this->hasMany(Personnel::class, 'office_id');
    }

    /** @return HasMany<RoutingDestination, $this> */
    public function routingDestinations(): HasMany
    {
        return $this->hasMany(RoutingDestination::class, 'office_id');
    }
}
