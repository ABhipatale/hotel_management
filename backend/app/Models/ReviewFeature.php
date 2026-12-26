<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Price list and defaults of the review features (platform admin). */
class ReviewFeature extends Model
{
    protected $guarded = ['id', 'key'];
    protected $casts = ['is_included' => 'boolean', 'price_once' => 'float', 'price_monthly' => 'float', 'price_yearly' => 'float', 'included_quantity' => 'integer'];
}
