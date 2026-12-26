<?php

namespace App\Models;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A physical NFC card. Its URL (token) never changes; which company it opens does. Cards belong to the platform until they are
 * assigned and can move between companies, so BelongsToCompany (stamps company_id, makes it immutable) does not fit:
 * the same fail-closed READ scope is applied here, and only the platform admin (unscoped) writes.
 */
class ReviewNfcCard extends Model
{
    public const STATUSES = ['unassigned', 'active', 'inactive', 'lost', 'damaged', 'replaced'];

    protected $guarded = ['id'];
    protected $casts = ['assigned_at' => 'datetime'];
    protected $appends = ['url'];

    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $q) {
            if (Tenant::isUnscoped()) {
                return;
            }
            Tenant::id() === null ? $q->whereRaw('1 = 0') : $q->where('review_nfc_cards.company_id', Tenant::id());
        });
        static::saving(function () {
            if (! Tenant::isUnscoped()) {
                throw new \LogicException('NFC cards are managed by the platform admin only.');
            }
        });
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function getUrlAttribute(): string
    {
        return config('reviews.public_url').'/nfc/'.$this->token;
    }
}
