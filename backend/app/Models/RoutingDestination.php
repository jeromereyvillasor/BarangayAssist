<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maps a concern category to the office (and optional default personnel)
 * that receives it. A NULL barangay_id applies the rule to every barangay.
 * AI routing recommendations may only choose from active rows.
 */
#[Table('routing_destinations', key: 'routing_id')]
#[Fillable(['category_id', 'office_id', 'barangay_id', 'personnel_id', 'notes', 'status'])]
class RoutingDestination extends Model
{
    /** @return BelongsTo<ConcernCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ConcernCategory::class, 'category_id');
    }

    /** @return BelongsTo<Office, $this> */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'office_id');
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class, 'barangay_id');
    }

    /** @return BelongsTo<Personnel, $this> */
    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class, 'personnel_id');
    }
}
