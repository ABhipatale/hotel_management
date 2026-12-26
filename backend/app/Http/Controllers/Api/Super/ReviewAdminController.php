<?php

namespace App\Http\Controllers\Api\Super;

use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BusinessReviewSetting;
use App\Models\Company;
use App\Models\ReviewAiProvider;
use App\Models\ReviewAiUsageLog;
use App\Models\ReviewFeature;
use App\Models\ReviewNfcCard;
use App\Models\ReviewSubscriptionFeature;
use App\Models\ReviewVisitEvent;
use App\Models\SubscriptionPayment;
use App\Services\Reviews\Ai\AiException;
use App\Services\Reviews\AiQuotaService;
use App\Services\Reviews\NfcCardService;
use App\Services\Reviews\ReviewAccess;
use App\Services\Reviews\ReviewAnalyticsService;
use App\Services\Reviews\ReviewConfig;
use App\Services\Reviews\ReviewGenerationService;
use App\Support\BizTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Platform admin > NFC & AI Reviews. All routes sit behind 'superadmin' (explicitly unscoped). */
class ReviewAdminController extends Controller
{
    public function __construct(private ReviewAccess $access, private ReviewConfig $config, private AiQuotaService $quota)
    {
    }

    public function overview(Request $r, ReviewAnalyticsService $analytics)
    {
        $d = $r->validate(['group' => 'sometimes|in:day,week,month']);
        $cards = ReviewNfcCard::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $near = DB::table('review_ai_quota_counters as q')->where('q.period', $this->quota->periods()['daily'])->where('q.scope', 'like', 'company:%')->orderByDesc('q.used')->limit(100)->pluck('used', 'scope');
        $settings = BusinessReviewSetting::with('company:id,name')->whereIn('company_id', $near->keys()->map(fn ($s) => (int) substr($s, 8)))->get();
        $warn = min($this->config->get('warn_at') ?: [80]);

        return [
            'businesses' => [
                'total' => Company::count(),
                'active' => Company::where('status', 'active')->count(),
                'review_pages' => BusinessReviewSetting::where('is_enabled', true)->whereHas('company')->count(),
            ],
            'cards' => ['total' => $cards->sum(), 'assigned' => ReviewNfcCard::whereNotNull('company_id')->count()] + collect(ReviewNfcCard::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($cards[$s] ?? 0)])->all(),
            'analytics' => $analytics->summary($d['group'] ?? 'day'),
            'quota' => $this->quota->report('global', $this->quota->globalLimits()),
            'ai_month' => $analytics->ai(BizTime::monthStart()),
            'ai_on' => config('reviews.ai_master_switch') && $this->config->get('ai_enabled'),
            'businesses_near_limit' => $settings->map(fn ($s) => ['id' => $s->company_id, 'name' => $s->company?->name, 'daily' => $this->quota->report('company:'.$s->company_id, $this->access->aiLimits($s))['daily']])
                ->filter(fn ($x) => $x['daily']['percent'] !== null && $x['daily']['percent'] >= $warn)->values(),
            'recent' => $this->recent(),
        ];
    }

    private function recent(): array
    {
        $visits = ReviewVisitEvent::with('company:id,name')->latest('id')->limit(12)->get()
            ->map(fn ($e) => ['at' => $e->created_at, 'what' => $e->type, 'channel' => $e->channel, 'company' => $e->company?->name]);
        $admin = AuditLog::where(fn ($q) => $q->where('action', 'like', 'super.nfc.%')->orWhere('action', 'like', 'super.reviews.%'))->latest('id')->limit(8)->get()
            ->map(fn ($l) => ['at' => $l->created_at, 'what' => $l->action, 'channel' => $l->meta['code'] ?? ($l->meta['count'] ?? null), 'company' => null]);

        return $visits->concat($admin)->sortByDesc('at')->take(15)->values()->all();
    }

    // ----- Businesses (the existing companies) -----
    public function businesses(Request $r)
    {
        $d = $r->validate(['search' => 'nullable|string|max:80', 'enabled' => 'nullable|boolean']);
        $page = Company::with('currentSubscription')
            ->when($d['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('uid', 'like', "%$s%")->orWhere('city', 'like', "%$s%")))
            ->when($r->filled('enabled'), fn ($q) => $q->{$r->boolean('enabled') ? 'whereIn' : 'whereNotIn'}('id', BusinessReviewSetting::where('is_enabled', true)->select('company_id')))
            ->orderBy('name')->paginate(20);
        $page->getCollection()->transform(fn ($c) => $this->row($c));

        return $page;
    }

    private function row(Company $c): array
    {
        $s = BusinessReviewSetting::forCompany($c);

        return [
            'id' => $c->id, 'uid' => $c->uid, 'name' => $c->name, 'slug' => $c->slug, 'logo_url' => $c->logo_url, 'status' => $c->status,
            'address' => $c->address, 'city' => $c->city,
            'subscription' => $c->currentSubscription ? ['ends_at' => $c->currentSubscription->ends_at, 'expired' => $c->currentSubscription->isExpired()] : null,
            'settings' => $s->only('is_enabled', 'category', 'area', 'latitude', 'longitude', 'google_review_url', 'ai_enabled', 'ai_daily_limit', 'ai_monthly_limit', 'bill_qr_enabled'),
            'page_open' => $this->access->pageOpen($c, $s),
            'review_url' => $this->access->pageUrl($c),
            'ai_blocked_by' => $this->access->aiBlockedBy($c, $s),
            'cards' => ReviewNfcCard::where('company_id', $c->id)->count(),
        ];
    }

    public function business(int $id)
    {
        $c = Company::with('currentSubscription')->findOrFail($id);
        $s = BusinessReviewSetting::forCompany($c);
        $grants = $this->access->grants($c);
        $on = $this->access->features($c);

        return $this->row($c) + [
            'ai_usage' => $this->quota->report('company:'.$id, $this->access->aiLimits($s)),
            'card_list' => ReviewNfcCard::where('company_id', $id)->orderBy('serial')->get(['id', 'code', 'token', 'label', 'status']),
            'card_limit' => $this->access->cardLimit($c),
            'features' => $this->access->catalog()->map(fn ($f) => $f->only('key', 'is_included', 'price_once', 'price_monthly', 'price_yearly') + ['on' => $on[$f->key] ?? false, 'grant' => $grants->get($f->key)?->only('is_active', 'billing_cycle', 'quantity', 'ends_at')])->values(),
        ];
    }

    public function updateBusiness(Request $r, int $id)
    {
        $c = Company::findOrFail($id);
        $d = $r->validate([
            'is_enabled' => 'sometimes|boolean',
            'category' => ['sometimes', Rule::in(array_column($this->config->get('business_types'), 'key'))],
            'area' => 'sometimes|nullable|string|max:80',
            'latitude' => 'sometimes|nullable|numeric|between:-90,90|required_with:longitude',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180|required_with:latitude',
            'google_review_url' => ['sometimes', 'nullable', 'string', 'max:500', ReviewController::googleRule()],
            'ai_enabled' => 'sometimes|boolean',
            'ai_daily_limit' => 'sometimes|nullable|integer|min:0|max:1000000',
            'ai_monthly_limit' => 'sometimes|nullable|integer|min:0|max:10000000',
        ]);
        BusinessReviewSetting::forCompany($c)->fill($d)->save();
        AuditLog::record('super.reviews.business', 'company', $id, ['fields' => array_keys($d)]);

        return $this->business($id);
    }

    /** Switches a review feature on / off for one company, and records money collected for it (offline, like the main subscription). */
    public function grant(Request $r, int $id, string $feature)
    {
        abort_unless(in_array($feature, config('reviews.features'), true), 404);
        $c = Company::findOrFail($id);
        $d = $r->validate([
            'is_active' => 'required|boolean',
            'billing_cycle' => 'nullable|in:once,monthly,yearly',
            'ends_at' => 'nullable|date',
            'quantity' => 'sometimes|integer|min:1|max:100000',
            'payment' => 'nullable|array',
            'payment.amount' => 'required_with:payment|numeric|min:0|max:100000000',
            'payment.method' => 'required_with:payment|in:cash,upi,bank,cheque,other',
        ]);
        DB::transaction(function () use ($c, $feature, $d) {
            $g = $this->access->grants($c)->get($feature) ?? (new ReviewSubscriptionFeature())->forceFill(['company_id' => $c->id, 'feature' => $feature]);
            $g->fill([
                'is_active' => $d['is_active'], 'billing_cycle' => $d['billing_cycle'] ?? null, 'quantity' => $d['quantity'] ?? $g->quantity ?? 1,
                'ends_at' => empty($d['ends_at']) ? null : BizTime::dayEnd(substr($d['ends_at'], 0, 10)), // through the end of that day in India
                'granted_by' => auth()->id(),
            ])->save();
            if (! empty($d['payment'])) {
                SubscriptionPayment::create([
                    'company_id' => $c->id, 'invoice_no' => 'INV-'.BizTime::now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                    'amount' => $d['payment']['amount'], 'billing_cycle' => $d['billing_cycle'] ?? null, 'mode' => 'offline', 'method' => $d['payment']['method'],
                    'note' => 'NFC & AI Reviews: '.str_replace('_', ' ', $feature), 'gateway' => 'offline', 'status' => 'paid', 'paid_at' => now(),
                ]);
            }
        });
        AuditLog::record('super.reviews.feature', 'company', $id, ['feature' => $feature, 'is_active' => $d['is_active'], 'amount' => $d['payment']['amount'] ?? null]);

        return $this->business($id);
    }

    // ----- NFC cards -----
    private function cardQuery(Request $r)
    {
        $d = $r->validate(['search' => 'nullable|string|max:80', 'status' => ['nullable', Rule::in(ReviewNfcCard::STATUSES)], 'company_id' => 'nullable|integer', 'from' => 'nullable|string|max:20', 'to' => 'nullable|string|max:20']);

        return ReviewNfcCard::with('company:id,name,uid,slug')
            ->when($d['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($d['company_id'] ?? null, fn ($q, $c) => $q->where('company_id', $c))
            ->when($d['from'] ?? null, fn ($q, $c) => $q->where('serial', '>=', (int) preg_replace('/\D/', '', $c)))
            ->when($d['to'] ?? null, fn ($q, $c) => $q->where('serial', '<=', (int) preg_replace('/\D/', '', $c)))
            ->when($d['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('code', 'like', "%$s%")->orWhere('token', strtoupper($s))->orWhere('label', 'like', "%$s%")->orWhereHas('company', fn ($c) => $c->where('name', 'like', "%$s%"))))
            ->orderBy('serial');
    }

    public function cards(Request $r)
    {
        return $this->cardQuery($r)->paginate(50);
    }

    public function generate(Request $r, NfcCardService $cards)
    {
        $d = $r->validate(['count' => 'required|integer|min:1|max:1000']);

        return response()->json($cards->generate($d['count'], $r->user()->id), 201);
    }

    public function card(int $id, ReviewAnalyticsService $analytics)
    {
        $c = ReviewNfcCard::with('company:id,name,uid,slug')->findOrFail($id);

        return ['card' => $c, 'replaced_by' => $c->replaced_by_id ? ReviewNfcCard::whereKey($c->replaced_by_id)->value('code') : null, 'analytics' => $analytics->summary('day', $id)];
    }

    /** One thing at a time: the label, the company, or the status. The URL on the card stays the same in every case. */
    public function updateCard(Request $r, int $id, NfcCardService $cards)
    {
        $card = ReviewNfcCard::findOrFail($id);
        $d = $r->validate([
            'label' => 'sometimes|nullable|string|max:80',
            'company_id' => ['sometimes', 'nullable', Rule::exists('companies', 'id')->whereNull('deleted_at')],
            'status' => ['sometimes', Rule::in(ReviewNfcCard::STATUSES)],
            'replacement_code' => 'nullable|string|max:20',
        ]);
        if (array_key_exists('company_id', $d)) {
            $cards->assign($card, $d['company_id'] ? Company::findOrFail($d['company_id']) : null);
        }
        if (isset($d['status']) && $d['status'] !== $card->status) {
            $new = empty($d['replacement_code']) ? null : ReviewNfcCard::where('code', strtoupper(trim($d['replacement_code'])))->first();
            abort_if(! empty($d['replacement_code']) && ! $new, 422, 'The replacement card was not found.');
            $cards->setStatus($card, $d['status'], $new);
        }
        if (array_key_exists('label', $d)) {
            $card->update(['label' => $d['label']]);
        }

        return $card->refresh()->load('company:id,name,uid,slug');
    }

    public function export(Request $r)
    {
        $q = $this->cardQuery($r);
        AuditLog::record('super.nfc.export', 'nfc_card');
        $safe = fn (?string $v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v; // a company name must not run as an Excel formula

        // Read inside the request (the superadmin scope ends before a streamed body is sent)
        $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF"); // so Excel shows Marathi names correctly
        fputcsv($f, ['Card', 'Programming URL', 'Status', 'Business', 'Business code', 'Label', 'Assigned at'], ',', '"', '');
        foreach ($q->lazy(500) as $c) {
            fputcsv($f, [$c->code, $c->url, $c->status, $safe($c->company?->name), $c->company?->uid, $safe($c->label), $c->assigned_at?->setTimezone(BizTime::tz())->format('Y-m-d H:i')], ',', '"', '');
        }
        rewind($f);

        return response(stream_get_contents($f), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="nfc-cards-'.BizTime::today().'.csv"']);
    }

    // ----- Settings, prices, AI providers -----
    public function settings()
    {
        $this->access->forgetCatalog();

        return [
            'settings' => $this->config->all(),
            'universal_url' => config('reviews.public_url').'/review',
            'ai_master_switch' => config('reviews.ai_master_switch'),
            'features' => $this->access->catalog()->values(),
            'providers' => ReviewAiProvider::orderBy('priority')->get()->map->summary(),
            'quota' => $this->quota->report('global', $this->quota->globalLimits()),
            'errors' => ReviewAiUsageLog::where('success', false)->where('created_at', '>=', now()->subDays(7))->latest('id')->limit(30)->get(['id', 'provider', 'model', 'error_code', 'latency_ms', 'created_at']),
        ];
    }

    public function saveSettings(Request $r)
    {
        $word = 'required|string|max:60';
        $d = $r->validate([
            'search_radius_m' => 'sometimes|integer|between:20,20000',
            'max_accuracy_m' => 'sometimes|integer|between:10,20000',
            'expired_policy' => 'sometimes|in:basic,block',
            'ai_enabled' => 'sometimes|boolean',
            'ai_provider' => ['sometimes', Rule::in(array_keys(config('reviews.providers')))],
            'ai_failover' => 'sometimes|boolean',
            'global_daily' => 'sometimes|nullable|integer|min:0|max:100000000',
            'global_monthly' => 'sometimes|nullable|integer|min:0|max:100000000',
            'business_daily' => 'sometimes|nullable|integer|min:0|max:1000000',
            'business_monthly' => 'sometimes|nullable|integer|min:0|max:10000000',
            'max_input_chars' => 'sometimes|integer|between:50,2000',
            'max_output_tokens' => 'sometimes|integer|between:100,4000',
            'timeout_s' => 'sometimes|integer|between:3,25',
            'warn_at' => 'sometimes|array|min:1|max:5',
            'warn_at.*' => 'integer|between:1,100|distinct',
            'business_types' => 'sometimes|array|min:1|max:30',
            'business_types.*.key' => ['required', 'regex:/^[a-z0-9_]{2,40}$/', 'distinct'],
            'business_types.*.en' => $word, 'business_types.*.mr' => $word, 'business_types.*.hi' => $word,
            'business_types.*.aspects' => 'required|array|min:1|max:12',
            'business_types.*.aspects.*.key' => ['required', 'regex:/^[a-z0-9_]{2,40}$/'],
            'business_types.*.aspects.*.en' => $word, 'business_types.*.aspects.*.mr' => $word, 'business_types.*.aspects.*.hi' => $word,
        ]);
        $limits = fn ($k) => array_key_exists($k, $d) ? $d[$k] : $this->config->get($k);
        abort_if(ReviewAiProvider::where('is_enabled', true)->where('is_paid', true)->exists() && ($limits('global_daily') === null || $limits('global_monthly') === null),
            422, 'A paid AI provider is switched on: keep a daily and a monthly platform limit.');
        $this->config->save($d);
        AuditLog::record('super.reviews.settings', null, null, ['fields' => array_keys($d)]);

        return $this->settings();
    }

    public function saveFeature(Request $r, string $key)
    {
        $f = ReviewFeature::where('key', $key)->firstOrFail();
        $f->update($r->validate([
            'is_included' => 'sometimes|boolean',
            'price_once' => 'sometimes|nullable|numeric|min:0|max:10000000',
            'price_monthly' => 'sometimes|nullable|numeric|min:0|max:10000000',
            'price_yearly' => 'sometimes|nullable|numeric|min:0|max:10000000',
            'included_quantity' => 'sometimes|nullable|integer|min:0|max:100000',
        ]));
        AuditLog::record('super.reviews.price', 'review_feature', $f->id, $f->only('key', 'is_included', 'price_once', 'price_monthly', 'price_yearly'));

        return $this->settings();
    }

    public function saveProvider(Request $r, string $key)
    {
        $p = ReviewAiProvider::where('key', $key)->firstOrFail();
        $d = $r->validate([
            'is_enabled' => 'sometimes|boolean',
            'is_paid' => 'sometimes|boolean',
            'priority' => 'sometimes|integer|between:1,100',
            'model' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:#^[A-Za-z0-9][A-Za-z0-9._:/-]*$#'],
            'api_key' => 'sometimes|nullable|string|min:10|max:400',
            'clear_key' => 'sometimes|boolean',
            'input_price' => 'sometimes|numeric|min:0|max:100000',
            'output_price' => 'sometimes|numeric|min:0|max:100000',
        ]);
        unset($d['clear_key']);
        if (empty($d['api_key'])) {
            unset($d['api_key']); // the panel never receives the key, so an empty field means "keep it"
        }
        if ($r->boolean('clear_key')) {
            $d['api_key'] = null;
        }
        $p->fill($d);
        abort_if($p->is_enabled && $p->is_paid && ($this->config->get('global_daily') === null || $this->config->get('global_monthly') === null),
            422, 'Set a daily and a monthly platform limit before switching on a paid provider.');
        $p->save();
        AuditLog::record('super.reviews.provider', 'review_ai_provider', $p->id, ['provider' => $key, 'enabled' => $p->is_enabled, 'paid' => $p->is_paid, 'model' => $p->modelName(), 'key_changed' => array_key_exists('api_key', $d)]);

        return $this->settings();
    }

    public function testProvider(string $key, ReviewGenerationService $ai)
    {
        $p = ReviewAiProvider::where('key', $key)->firstOrFail();
        try {
            $ai->test($p);

            return ['ok' => true, 'model' => $p->modelName()];
        } catch (AiException $e) {
            return ['ok' => false, 'reason' => $e->reason, 'model' => $p->modelName()];
        }
    }
}
