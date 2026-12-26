<?php

namespace App\Services\Reviews;

use App\Models\BusinessReviewSetting;
use App\Models\Company;
use App\Support\Tenant;
use Illuminate\Support\Collection;

/** Finds the business behind the one universal QR code: by position, or by typing its name. The position is used once and not kept. */
class BusinessFinder
{
    private const LIMIT = 15;

    public function __construct(private ReviewConfig $config, private ReviewAccess $access)
    {
    }

    /** @return array{accuracy_ok: bool, radius_m: int, businesses: array} */
    public function nearby(float $lat, float $lng, float $accuracy): array
    {
        $radius = (int) $this->config->get('search_radius_m');
        $ok = $accuracy <= (int) $this->config->get('max_accuracy_m');
        // The real position can be anywhere inside the accuracy circle: look that much further (at most twice the radius)
        $reach = $radius + min($accuracy, $radius);

        // A square around the point first (uses the index), then the exact distance
        $dLat = rad2deg($reach / 6371000);
        $dLng = min(180.0, $dLat / max(0.01, cos(deg2rad($lat))));
        $rows = $this->open(fn ($q) => $q->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])->whereBetween('longitude', [$lng - $dLng, $lng + $dLng]), 200)
            ->map(fn ($s) => ['s' => $s, 'm' => self::distance($lat, $lng, $s->latitude, $s->longitude)])
            ->filter(fn ($r) => $r['m'] <= $reach)->sortBy('m')->take(self::LIMIT);

        return ['accuracy_ok' => $ok, 'radius_m' => $radius, 'businesses' => $rows->map(fn ($r) => $this->card($r['s'], (int) round($r['m'])))->values()->all()];
    }

    public function search(string $q): array
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';

        return $this->open(fn ($b) => $b->where(fn ($w) => $w
            ->whereRaw("area LIKE ? ESCAPE '!'", [$like])
            ->orWhereHas('company', fn ($c) => $c->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("city LIKE ? ESCAPE '!'", [$like])->orWhere('uid', strtoupper($q)))), 40)
            ->sortBy(fn ($s) => [mb_stripos($s->company->name, $q) === 0 ? 0 : 1, $s->company->name])
            ->take(self::LIMIT)->map(fn ($s) => $this->card($s))->values()->all();
    }

    /** Great-circle distance in metres (Haversine). */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }

    private function open(callable $where, int $limit): Collection
    {
        return Tenant::unscoped(fn () => BusinessReviewSetting::with('company')->where('is_enabled', true)
            ->whereHas('company', fn ($c) => $c->whereIn('status', ['trial', 'active']))
            ->tap($where)->limit($limit)->get()
            ->filter(fn ($s) => $this->access->pageOpen($s->company, $s)));
    }

    /** Only what is written on the shop's own signboard. */
    private function card(BusinessReviewSetting $s, ?int $metres = null): array
    {
        $c = $s->company;

        return [
            'slug' => $c->slug, 'name' => $c->name, 'logo_url' => $c->logo_url, 'area' => $s->area, 'city' => $c->city, 'address' => $c->address,
            'category' => collect($this->config->businessType($s->category))->only('key', 'en', 'mr', 'hi')->all(),
        ] + ($metres === null ? [] : ['distance_m' => $metres]);
    }
}
