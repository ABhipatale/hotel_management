<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessReviewSetting;
use App\Models\Company;
use App\Models\ReviewNfcCard;
use App\Services\Reviews\Ai\AiException;
use App\Services\Reviews\BusinessFinder;
use App\Services\Reviews\GoogleReviewUrl;
use App\Services\Reviews\ReviewAccess;
use App\Services\Reviews\ReviewAnalyticsService;
use App\Services\Reviews\ReviewConfig;
use App\Services\Reviews\ReviewGenerationService;
use App\Services\Reviews\ReviewSession;
use App\Support\Tenant;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * The customer's side of NFC & AI Google Reviews (no login). The business comes from the card's token or the public slug, both looked up
 * on the server. The rating never changes what the customer may do: the Google link is the same for one star and for five.
 */
class PublicReviewController extends Controller
{
    public function __construct(private ReviewAccess $access, private ReviewConfig $config, private ReviewSession $sessions, private ReviewAnalyticsService $analytics)
    {
    }

    /** Universal QR, step 1: shops around the customer. The position is used for this answer only. */
    public function nearby(Request $r, BusinessFinder $finder)
    {
        $d = $r->validate(['latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180', 'accuracy' => 'required|numeric|min:0|max:10000000']);

        return $finder->nearby((float) $d['latitude'], (float) $d['longitude'], (float) $d['accuracy']);
    }

    public function search(Request $r, BusinessFinder $finder)
    {
        $d = $r->validate(['q' => 'required|string|min:2|max:80']);

        return ['businesses' => $finder->search(trim($d['q']))];
    }

    public function nfc(Request $r, string $token)
    {
        $card = preg_match('/^[A-Za-z0-9-]{8,40}$/', $token)
            ? Tenant::unscoped(fn () => ReviewNfcCard::with('company')->where('token', strtoupper($token))->first())
            : null;
        if (! $card) {
            $this->refuse(404, 'card_unknown', 'This card is not recognised.');
        }
        if ($card->status === 'unassigned' || ! $card->company) {
            $this->refuse(404, 'card_unassigned', 'This card is not set up yet.');
        }
        if ($card->status !== 'active' || ! $this->access->features($card->company)['nfc_card']) {
            $this->refuse(410, 'card_inactive', 'This card is not active any more.');
        }

        return $this->page($r, $card->company, 'nfc', $card->id);
    }

    public function show(Request $r, string $slug)
    {
        return $this->page($r, $this->company($slug), ReviewAnalyticsService::SOURCES[$r->query('s')] ?? 'link');
    }

    /** An AI draft from the customer's own words. Whatever goes wrong, the page keeps their text and the Google button. */
    public function draft(Request $r, string $slug, ReviewGenerationService $ai)
    {
        $company = $this->company($slug);
        $settings = $this->openSettings($company);
        $type = $this->config->businessType($settings->category);
        $aspects = collect($type['aspects'])->keyBy('key');

        $d = $r->validate([
            'session' => 'required|string|max:600',
            'answer' => 'nullable|string|max:20',
            'rating' => 'required|integer|between:1,5',
            'language' => 'required|in:en,mr,hi',
            'feedback' => 'nullable|string|max:'.(int) $this->config->get('max_input_chars'),
            'aspects' => 'nullable|array|max:20',
            'aspects.*.key' => 'required|string|distinct|in:'.$aspects->keys()->implode(','),
            'aspects.*.sentiment' => 'required|in:good,okay,bad',
        ]);
        $feedback = trim((string) ($d['feedback'] ?? ''));
        // Stars alone say nothing about the visit: the AI would have to make something up
        if (mb_strlen($feedback) < 3 && empty($d['aspects'])) {
            $this->refuse(422, 'need_details', 'Please tell us a little about your visit first.');
        }

        $pass = $this->sessions->read($d['session'], $company->id);
        if (! $pass || ! $this->sessions->solved($d['session'], $d['answer'] ?? '')) {
            $this->refuse(403, 'session', 'This page was open for too long. Please open it again.');
        }
        if ($why = $this->sessions->takeDraft($pass)) {
            $this->refuse(429, $why, $why === 'duplicate' ? 'Your draft is already being written.' : 'You have used all AI drafts for this visit. You can still edit the text yourself.');
        }
        try {
            $text = $ai->draft($company, $settings, [
                'rating' => (int) $d['rating'], 'language' => $d['language'], 'feedback' => $feedback,
                'aspects' => array_map(fn ($a) => ['label' => $aspects[$a['key']]['en'], 'sentiment' => $a['sentiment']], $d['aspects'] ?? []),
            ]);
        } catch (AiException) {
            // the reason is in the admin panel; the customer only needs to know what to do next
            $this->refuse(503, 'ai_unavailable', 'The AI helper is not available right now. You can write your review yourself below.');
        } finally {
            $this->sessions->draftDone($pass);
        }

        return ['text' => $text];
    }

    /** Counts a tap on "Open Google Reviews" / "Copy" once per page visit. It does not mean a review was posted. */
    public function event(Request $r, string $slug)
    {
        $d = $r->validate(['type' => 'required|in:google_click,copy', 'session' => 'required|string|max:600']);
        $company = $this->company($slug);
        $pass = $this->sessions->read($d['session'], $company->id);
        if ($pass && ReviewSession::firstTime($d['type'].'|'.$pass['n'], config('reviews.session_ttl_min'))) {
            Tenant::as($company, fn () => $this->analytics->record($company->id, $d['type'], $pass['s'], $pass['k']));
        }

        return response()->noContent();
    }

    private function page(Request $r, Company $c, string $channel, ?int $cardId = null): array
    {
        $s = $this->openSettings($c);

        // One visit per person and half hour. `v` is a random number the page keeps in this browser tab; it is not stored.
        $visitor = preg_match('/^[a-z0-9]{8,32}$/', (string) $r->query('v')) ? $r->query('v') : $r->ip().'|'.$r->userAgent();
        if (ReviewSession::firstTime("visit|{$c->id}|{$channel}|{$cardId}|{$visitor}", 30)) {
            Tenant::as($c, fn () => $this->analytics->record($c->id, 'visit', $channel, $cardId));
        }
        $type = $this->config->businessType($s->category);

        return [
            'business' => [
                'slug' => $c->slug, 'name' => $c->name, 'logo_url' => $c->logo_url, 'cover_url' => $s->cover_url,
                'address' => $c->address, 'area' => $s->area, 'city' => $c->city,
                'category' => collect($type)->only('key', 'en', 'mr', 'hi')->all(),
                'default_language' => in_array($c->default_language, $s->offeredLanguages(), true) ? $c->default_language : $s->offeredLanguages()[0],
                'languages' => $s->offeredLanguages(),
            ],
            'aspects' => $type['aspects'],
            'google_review_url' => GoogleReviewUrl::isValid($s->google_review_url) ? $s->google_review_url : null,
            'ai' => ['available' => $this->access->aiBlockedBy($c, $s) === null, 'max_chars' => (int) $this->config->get('max_input_chars')],
            'session' => $this->sessions->issue($c->id, $channel, $cardId),
            'puzzle_bits' => (int) config('reviews.pow_bits'),
        ];
    }

    private function company(string $slug): Company
    {
        $c = Company::where('slug', $slug)->first();
        if (! $c) {
            $this->refuse(404, 'business_unknown', 'We could not find this business.');
        }

        return $c;
    }

    private function openSettings(Company $c): BusinessReviewSetting
    {
        $s = BusinessReviewSetting::forCompany($c);
        if (! $this->access->pageOpen($c, $s)) {
            $this->refuse(404, 'business_unavailable', 'This business is not taking reviews here at the moment.');
        }

        return $s;
    }

    private function refuse(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(['code' => $code, 'message' => $message], $status));
    }
}
