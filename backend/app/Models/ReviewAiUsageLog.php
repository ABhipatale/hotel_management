<?php

namespace App\Models;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One row per call to an AI provider: counts and codes only, never the customer's words or the draft. */
class ReviewAiUsageLog extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['success' => 'boolean', 'cost_usd' => 'float'];

    protected static function booted(): void
    {
        // company_id is empty for the admin's connection test, so BelongsToCompany does not fit; reads fail closed the same way
        static::addGlobalScope('company', function (Builder $q) {
            if (! Tenant::isUnscoped()) {
                Tenant::id() === null ? $q->whereRaw('1 = 0') : $q->where('review_ai_usage_logs.company_id', Tenant::id());
            }
        });
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
