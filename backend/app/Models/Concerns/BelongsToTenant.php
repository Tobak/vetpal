<?php

namespace App\Models\Concerns;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;

/**
 * A clinic record: queries see only the current user's (App\Support\Tenant),
 * so a related record (an appointment's patient) is the user's own too —
 * codes repeat between users.
 */
trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', fn (Builder $q) => $q->where($q->getModel()->getTable().'.user_id', Tenant::id()));
    }
}
