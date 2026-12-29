<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Own cash put in the drawer as change ('in') or taken back ('out'). Not a sale, not an expense. */
class CashFloatEntry extends Model
{
    use BelongsToBranch, BelongsToCompany;

    protected $guarded = ['id', 'company_id'];
    protected $casts = ['amount' => 'float'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
