<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** A review feature sold / switched on (or off) for one company. */
class ReviewSubscriptionFeature extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];
    protected $casts = ['is_active' => 'boolean', 'ends_at' => 'datetime', 'quantity' => 'integer'];

    public function isRunning(): bool
    {
        return $this->is_active && ($this->ends_at === null || $this->ends_at->isFuture());
    }
}
