<?php

namespace App\Services\Reviews;

use App\Support\BizTime;
use Illuminate\Support\Facades\DB;

/**
 * ABill's own request limits (not the provider's). A request is counted BEFORE the provider is called with one conditional
 * UPDATE per counter, so simultaneous requests can never go over a limit. Plain SQL: works on shared hosting without Redis.
 * Days and months follow the Indian clock.
 */
class AiQuotaService
{
    public function periods(): array
    {
        return ['daily' => 'd:'.BizTime::today(), 'monthly' => 'm:'.BizTime::now()->format('Y-m')];
    }

    /**
     * Takes one request from the day and the month together, or from neither.
     *
     * @param  array{daily: ?int, monthly: ?int}  $limits  null = no limit (still counted)
     * @return array|null the reservation (for release()), or null when a limit is reached
     */
    public function reserve(string $scope, array $limits): ?array
    {
        $periods = $this->periods();
        $rows = array_map(fn ($p) => ['scope' => $scope, 'period' => $p, 'used' => 0, 'created_at' => now(), 'updated_at' => now()], array_values($periods));
        DB::table('review_ai_quota_counters')->insertOrIgnore($rows);

        try {
            DB::transaction(function () use ($scope, $periods, $limits) {
                foreach ($periods as $kind => $period) {
                    $limit = $limits[$kind] ?? null;
                    $taken = DB::table('review_ai_quota_counters')->where('scope', $scope)->where('period', $period)
                        ->when($limit !== null, fn ($q) => $q->where('used', '<', $limit))
                        ->increment('used', 1, ['updated_at' => now()]);
                    if (! $taken) {
                        throw new \OverflowException('limit reached'); // undoes the counter that was already raised
                    }
                }
            }, 3);
        } catch (\OverflowException) {
            return null;
        }

        return ['scope' => $scope, 'periods' => array_values($periods)];
    }

    /** Gives a business its request back when no draft could be made. */
    public function release(array $reservation): void
    {
        DB::table('review_ai_quota_counters')->where('scope', $reservation['scope'])->whereIn('period', $reservation['periods'])
            ->where('used', '>', 0)->decrement('used');
    }

    /** @return array{daily: int, monthly: int} */
    public function used(string $scope): array
    {
        $periods = $this->periods();
        $rows = DB::table('review_ai_quota_counters')->where('scope', $scope)->whereIn('period', $periods)->pluck('used', 'period');

        return array_map(fn ($p) => (int) ($rows[$p] ?? 0), $periods);
    }

    public function exhausted(int $companyId, array $businessLimits): bool
    {
        $over = fn (array $used, array $limits) => collect($limits)->contains(fn ($l, $k) => $l !== null && $used[$k] >= $l);

        return $over($this->used('company:'.$companyId), $businessLimits) || $over($this->used('global'), $this->globalLimits());
    }

    public function globalLimits(): array
    {
        $c = app(ReviewConfig::class);

        return ['daily' => $c->get('global_daily'), 'monthly' => $c->get('global_monthly')];
    }

    /** Usage against the limits, with the highest warning step that was passed (80 / 90 / 100...). */
    public function report(string $scope, array $limits): array
    {
        $used = $this->used($scope);
        $steps = app(ReviewConfig::class)->get('warn_at');
        $out = [];
        foreach ($used as $k => $n) {
            $limit = $limits[$k] ?? null;
            $pct = $limit === null ? null : ($limit === 0 ? 100 : (int) floor($n * 100 / $limit));
            $out[$k] = [
                'used' => $n, 'limit' => $limit, 'remaining' => $limit === null ? null : max(0, $limit - $n), 'percent' => $pct,
                'warning' => $pct === null ? null : collect($steps)->filter(fn ($s) => $pct >= $s)->max(),
            ];
        }

        return $out;
    }
}
