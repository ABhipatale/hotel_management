<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPayment extends Model
{
    protected $guarded = ['id'];
    protected $casts = [
        'paid_at' => 'datetime',
        'checked_at' => 'datetime',
        'refunded_amount' => 'float',
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
