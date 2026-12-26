<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BusinessReviewSetting;
use App\Models\ReviewNfcCard;
use App\Services\ImageService;
use App\Services\Reviews\AiQuotaService;
use App\Services\Reviews\GoogleReviewUrl;
use App\Services\Reviews\ReviewAccess;
use App\Services\Reviews\ReviewAnalyticsService;
use App\Services\Reviews\ReviewConfig;
use App\Support\BizTime;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Business owner > Google Reviews. Everything is the signed-in company's own (tenant middleware + scoped models). */
class ReviewController extends Controller
{
    public function __construct(private ReviewAccess $access, private ReviewConfig $config)
    {
    }

    public function show(AiQuotaService $quota)
    {
        $c = Tenant::company();
        $s = BusinessReviewSetting::forCompany($c);

        return [
            'settings' => $s->only('is_enabled', 'category', 'area', 'latitude', 'longitude', 'google_review_url', 'cover_url', 'bill_qr_enabled', 'bill_qr_language') + ['languages' => $s->offeredLanguages()],
            'types' => collect($this->config->get('business_types'))->map(fn ($t) => collect($t)->only('key', 'en', 'mr', 'hi'))->values(),
            'review_url' => $this->access->pageUrl($c),
            'qr_url' => $this->access->pageUrl($c, 'o'),
            'page_open' => $this->access->pageOpen($c, $s),
            'features' => $this->access->features($c),
            'feature_ends' => $this->access->grants($c)->map(fn ($g) => $g->ends_at),
            'ai' => ['blocked_by' => $this->access->aiBlockedBy($c, $s), 'usage' => $quota->report('company:'.$c->id, $this->access->aiLimits($s))],
            'cards' => ReviewNfcCard::orderBy('serial')->get(['id', 'code', 'token', 'label', 'status', 'assigned_at'])->makeHidden('token'),
        ];
    }

    public function update(Request $r, ImageService $images)
    {
        $c = Tenant::company();
        $d = $r->validate([
            'is_enabled' => 'sometimes|boolean',
            'category' => ['sometimes', Rule::in(array_column($this->config->get('business_types'), 'key'))],
            'area' => 'sometimes|nullable|string|max:80',
            'latitude' => 'sometimes|nullable|numeric|between:-90,90|required_with:longitude',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180|required_with:latitude',
            'google_review_url' => ['sometimes', 'nullable', 'string', 'max:500', self::googleRule()],
            'languages' => 'sometimes|array|min:1',
            'languages.*' => 'in:en,mr,hi|distinct',
            'bill_qr_enabled' => 'sometimes|boolean',
            'bill_qr_language' => 'sometimes|in:auto,en,mr,hi',
            'cover' => 'sometimes|image|max:4096',
            'remove_cover' => 'sometimes|boolean',
        ]);
        unset($d['cover'], $d['remove_cover']);
        $s = BusinessReviewSetting::forCompany($c);
        $old = $s->cover_path;
        if ($r->hasFile('cover')) {
            $s->cover_path = $images->store($r->file('cover'), 'covers', 1200, null);
        } elseif ($r->boolean('remove_cover')) {
            $s->cover_path = null;
        }
        $s->fill($d)->save();
        if ($old && $old !== $s->cover_path) {
            $images->delete($old); // only after the new one is safely stored
        }
        AuditLog::record('reviews.update', 'company', $c->id, ['fields' => array_keys($d)]);

        return $this->show(app(AiQuotaService::class));
    }

    public function analytics(Request $r, ReviewAnalyticsService $analytics)
    {
        $d = $r->validate(['group' => 'sometimes|in:day,week,month']);
        $advanced = $this->access->features(Tenant::company())['advanced_analytics'];
        $group = $advanced ? ($d['group'] ?? 'day') : 'day';

        return $analytics->summary($group) + [
            'group' => $group,
            'ai_month' => collect($analytics->ai(BizTime::monthStart()))->only('requests', 'success', 'failed'),
            'advanced' => $advanced ? $analytics->breakdown($group) : null,
        ];
    }

    public static function googleRule(): \Closure
    {
        return function (string $attr, mixed $value, \Closure $fail): void {
            if ($value && ! GoogleReviewUrl::isValid($value)) {
                $fail('Paste the review link from your Google Business Profile (it starts with https://g.page/ or another Google Maps address).');
            }
        };
    }
}
