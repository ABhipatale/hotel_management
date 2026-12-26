<?php

namespace App\Services\Reviews;

use App\Models\ReviewAiUsageLog;
use App\Models\ReviewNfcCard;
use App\Models\ReviewVisitEvent;
use App\Support\BizTime;
use App\Support\Tenant;
use Carbon\Carbon;

/** Counts of anonymous events. Queries go through the tenant scope, so an owner only ever sees their own numbers. */
class ReviewAnalyticsService
{
    /** Channels as they appear in the short ?s= part of a link. */
    public const SOURCES = ['q' => 'qr', 'b' => 'bill', 'o' => 'business'];

    public function record(int $companyId, string $type, string $channel, ?int $cardId = null): void
    {
        // counting must never stop a customer from reaching the page
        rescue(fn () => ReviewVisitEvent::forceCreate(['company_id' => $companyId, 'type' => $type, 'channel' => $channel, 'nfc_card_id' => $cardId]));
    }

    /** @return array{today: array, total: array, series: array} */
    public function summary(string $group = 'day', ?int $cardId = null): array
    {
        [$from, $slots] = $this->slots($group);
        $day = BizTime::dateSql('created_at');
        $events = ReviewVisitEvent::where('created_at', '>=', $from)->when($cardId, fn ($q) => $q->where('nfc_card_id', $cardId))
            ->selectRaw("$day as d, type, channel, COUNT(*) as n")->groupByRaw("$day, type, channel")->get();
        $drafts = $cardId ? collect() : ReviewAiUsageLog::where('created_at', '>=', $from)->whereNotNull('company_id')->where('success', true)
            ->selectRaw("$day as d, COUNT(*) as n")->groupByRaw($day)->get();

        $zero = ['nfc' => 0, 'qr' => 0, 'clicks' => 0, 'drafts' => 0];
        $series = array_fill_keys($slots, $zero);
        $today = $total = $zero;
        $add = function (string $d, string $what, int $n) use (&$series, &$today, &$total, $group) {
            $slot = $this->slotOf($d, $group);
            if (isset($series[$slot])) {
                $series[$slot][$what] += $n;
                $total[$what] += $n;
            }
            if ($d === BizTime::today()) {
                $today[$what] += $n;
            }
        };
        foreach ($events as $e) {
            if ($e->type === 'google_click') {
                $add($e->d, 'clicks', (int) $e->n);
            } elseif ($e->type === 'visit' && $e->channel !== 'link') {
                $add($e->d, $e->channel === 'nfc' ? 'nfc' : 'qr', (int) $e->n); // every kind of QR code together
            }
        }
        foreach ($drafts as $r) {
            $add($r->d, 'drafts', (int) $r->n);
        }

        return ['today' => $today, 'total' => $total, 'series' => collect($series)->map(fn ($v, $k) => ['date' => $k] + $v)->values()->all()];
    }

    /** Visits per channel and per card (the "advanced analytics" feature). */
    public function breakdown(string $group = 'day'): array
    {
        [$from] = $this->slots($group);
        $q = fn () => ReviewVisitEvent::where('created_at', '>=', $from)->where('type', 'visit');
        $byCard = $q()->whereNotNull('nfc_card_id')->selectRaw('nfc_card_id, COUNT(*) as n')->groupBy('nfc_card_id')->orderByDesc('n')->limit(20)->pluck('n', 'nfc_card_id');
        $cards = ReviewNfcCard::whereIn('id', $byCard->keys())->get(['id', 'code', 'label'])->keyBy('id');

        return [
            'channels' => $q()->selectRaw('channel, COUNT(*) as n')->groupBy('channel')->pluck('n', 'channel'),
            'cards' => $byCard->map(fn ($n, $id) => isset($cards[$id]) ? ['code' => $cards[$id]->code, 'label' => $cards[$id]->label, 'visits' => (int) $n] : null)->filter()->values(),
        ];
    }

    /** AI use and estimated cost since a moment. */
    public function ai(Carbon $from): array
    {
        $r = ReviewAiUsageLog::where('created_at', '>=', $from)
            ->selectRaw('COUNT(*) as calls, COALESCE(SUM(CASE WHEN success THEN 1 ELSE 0 END), 0) as ok, COALESCE(SUM(input_tokens), 0) as tin, COALESCE(SUM(output_tokens), 0) as tout, COALESCE(SUM(cost_usd), 0) as cost')->toBase()->first();

        return ['requests' => (int) $r->calls, 'success' => (int) $r->ok, 'failed' => $r->calls - $r->ok, 'input_tokens' => (int) $r->tin, 'output_tokens' => (int) $r->tout, 'cost_usd' => round((float) $r->cost, 4)];
    }

    /** @return array{0: Carbon, 1: string[]} start (UTC) and the labels of 30 days / 12 weeks / 12 months */
    private function slots(string $group): array
    {
        $now = BizTime::now();
        $start = match ($group) {
            'week' => $now->copy()->startOfWeek()->subWeeks(11),
            'month' => $now->copy()->startOfMonth()->subMonths(11),
            default => $now->copy()->startOfDay()->subDays(29),
        };
        $slots = [];
        for ($d = $start->copy(); $d <= $now; $group === 'week' ? $d->addWeek() : ($group === 'month' ? $d->addMonth() : $d->addDay())) {
            $slots[] = $this->slotOf($d->toDateString(), $group);
        }

        return [$start->copy()->utc(), $slots];
    }

    private function slotOf(string $date, string $group): string
    {
        return match ($group) {
            'week' => Carbon::parse($date)->startOfWeek()->toDateString(),
            'month' => substr($date, 0, 7),
            default => $date,
        };
    }
}
