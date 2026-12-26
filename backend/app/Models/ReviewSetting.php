<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Platform-wide review settings (see App\Services\Reviews\ReviewConfig). */
class ReviewSetting extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['value' => 'json'];
}
