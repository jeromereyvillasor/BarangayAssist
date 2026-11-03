<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Table('barangays', key: 'barangay_id')]
#[Fillable(['barangay_name', 'status'])]
class Barangay extends Model
{
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', 'active');
    }

    /** @return HasMany<Office, $this> */
    public function offices(): HasMany
    {
        return $this->hasMany(Office::class, 'barangay_id');
    }

    /** @return HasMany<Concern, $this> */
    public function concerns(): HasMany
    {
        return $this->hasMany(Concern::class, 'barangay_id');
    }

    /** @return HasMany<EventRequest, $this> */
    public function eventRequests(): HasMany
    {
        return $this->hasMany(EventRequest::class, 'barangay_id');
    }
}
