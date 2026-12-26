<?php

namespace App\Services\Reviews;

use App\Models\BusinessReviewSetting;
use App\Models\Company;
use App\Models\ReviewAiProvider;
use App\Models\ReviewFeature;
use App\Models\ReviewNfcCard;
use App\Models\ReviewSubscriptionFeature;
use App\Services\SubscriptionService;
use App\Support\Tenant;

/** Who may use what: the company's status, its ABill subscription, and the review features it has. */
class ReviewAccess
{
    private ?\Illuminate\Support\Collection $catalog = null;

    public function __construct(private ReviewConfig $config, private SubscriptionService $subs, private AiQuotaService $quota)
    {
    }

    public function catalog(): \Illuminate\Support\Collection
    {
        return $this->catalog ??= ReviewFeature::all()->keyBy('key');
    }

    public function forgetCatalog(): void
    {
        $this->catalog = null;
    }

    /** @return array<string, bool> every review feature => may this company use it now */
    public function features(Company $c): array
    {
        $own = $this->grants($c);
        $out = [];
        foreach (config('reviews.features') as $key) {
            $g = $own[$key] ?? null;
            $out[$key] = $g && ! $g->is_active ? false : ($g?->isRunning() || (bool) $this->catalog()->get($key)?->is_included);
        }

        return $out;
    }

    public function grants(Company $c): \Illuminate\Support\Collection
    {
        return ReviewSubscriptionFeature::withoutGlobalScope('company')->where('company_id', $c->id)->get()->keyBy('feature');
    }

    public function subscriptionExpired(Company $c): bool
    {
        return (bool) $this->subs->state($c)['expired'];
    }

    /** May the public see this company's review page? An exhausted AI quota or an AI failure never closes it. */
    public function pageOpen(Company $c, BusinessReviewSetting $s): bool
    {
        return ! $c->trashed()
            && in_array($c->status, ['trial', 'active'], true)
            && $s->is_enabled
            && $this->features($c)['google_review']
            && ! ($this->config->get('expired_policy') === 'block' && $this->subscriptionExpired($c));
    }

    /** null = AI drafts are available; otherwise why not. */
    public function aiBlockedBy(Company $c, BusinessReviewSetting $s): ?string
    {
        return match (true) {
            ! config('reviews.ai_master_switch') || ! $this->config->get('ai_enabled') || ! $s->ai_enabled => 'disabled',
            $this->subscriptionExpired($c) => 'subscription',
            ! $this->features($c)['ai_assistant'] => 'plan',
            ! ReviewAiProvider::where('is_enabled', true)->get()->contains(fn ($p) => $p->isConfigured()) => 'not_configured',
            $this->quota->exhausted($c->id, $this->aiLimits($s)) => 'quota',
            default => null,
        };
    }

    /** @return array{daily: ?int, monthly: ?int} */
    public function aiLimits(BusinessReviewSetting $s): array
    {
        return [
            'daily' => $s->ai_daily_limit ?? $this->config->get('business_daily'),
            'monthly' => $s->ai_monthly_limit ?? $this->config->get('business_monthly'),
        ];
    }

    /** Most cards this company may hold (null = no limit). */
    public function cardLimit(Company $c): ?int
    {
        $features = $this->features($c);
        if (! $features['nfc_card']) {
            return 0;
        }
        $included = $this->catalog()->get('nfc_card')?->included_quantity;
        if ($included === null) {
            return null;
        }
        $extra = $this->grants($c)->get('extra_cards');

        return $included + ($features['extra_cards'] && $extra ? $extra->quantity : 0);
    }

    public function cardsInUse(Company $c): int
    {
        return Tenant::unscoped(fn () => ReviewNfcCard::where('company_id', $c->id)->whereIn('status', ['active', 'inactive'])->count());
    }

    public function pageUrl(Company $c, ?string $source = null): string
    {
        return config('reviews.public_url').'/review/'.$c->slug.($source ? '?s='.$source : '');
    }

    /**
     * The review QR printed on this company's bills, or null. Never throws: a bill must print whatever happens here
     * (also when the new files are uploaded before the database step).
     *
     * @return array{url: string, language: string}|null
     */
    public function billQr(Company $c): ?array
    {
        return rescue(function () use ($c) {
            $s = BusinessReviewSetting::forCompany($c);

            return $s->bill_qr_enabled && $this->pageOpen($c, $s)
                ? ['url' => $this->pageUrl($c, 'b'), 'language' => $s->bill_qr_language]
                : null;
        }, null, false);
    }
}
