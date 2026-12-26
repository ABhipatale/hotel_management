<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class BusinessReviewSetting extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];
    protected $casts = ['is_enabled' => 'boolean', 'bill_qr_enabled' => 'boolean', 'ai_enabled' => 'boolean', 'languages' => 'array', 'latitude' => 'float', 'longitude' => 'float', 'ai_daily_limit' => 'integer', 'ai_monthly_limit' => 'integer'];
    protected $attributes = ['is_enabled' => false, 'category' => 'restaurant', 'bill_qr_enabled' => false, 'bill_qr_language' => 'auto', 'ai_enabled' => true];
    protected $appends = ['cover_url'];

    public function getCoverUrlAttribute(): ?string
    {
        return $this->cover_path ? asset('storage/'.$this->cover_path) : null;
    }

    /** @return string[] languages the customer can choose */
    public function offeredLanguages(): array
    {
        return array_values(array_intersect(['en', 'mr', 'hi'], $this->languages ?: ['en', 'mr', 'hi'])) ?: ['en', 'mr', 'hi'];
    }

    /** This company's settings, saved or not yet. Works in any tenant context: the company is always given by the server. */
    public static function forCompany(Company $c): self
    {
        $s = static::withoutGlobalScope('company')->where('company_id', $c->id)->first();
        if (! $s) {
            $s = (new self(['category' => $c->business_type === 'cafe' ? 'cafe' : 'restaurant']))->forceFill(['company_id' => $c->id]);
        }

        return $s->setRelation('company', $c);
    }
}
