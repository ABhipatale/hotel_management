<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** Anonymous: what happened and through which channel. No IP address, device or location. */
class ReviewVisitEvent extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;
    protected $guarded = ['id'];
}
