<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Table('concern_categories', key: 'category_id')]
#[Fillable(['category_name', 'description', 'status'])]
class ConcernCategory extends Model
{
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', 'active');
    }

    /** @return HasMany<RoutingDestination, $this> */
    public function routingDestinations(): HasMany
    {
        return $this->hasMany(RoutingDestination::class, 'category_id');
    }

    /** @return HasMany<Concern, $this> */
    public function concerns(): HasMany
    {
        return $this->hasMany(Concern::class, 'category_id');
    }
}
