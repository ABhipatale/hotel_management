<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One ingredient of a dish: "150 g paneer for one Paneer Chilli". */
class RecipeLine extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    public function inventoryItem()
    {
        return $this->belongsTo(InventoryItem::class);
    }
}
