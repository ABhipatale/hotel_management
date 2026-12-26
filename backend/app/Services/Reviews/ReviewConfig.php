<?php

namespace App\Services\Reviews;

use App\Models\ReviewSetting;

/** Platform-wide review settings: what the admin saved, on top of the defaults in config/reviews.php. */
class ReviewConfig
{
    private ?array $all = null;

    public function all(): array
    {
        return $this->all ??= array_merge(config('reviews.defaults'), ReviewSetting::pluck('value', 'key')->only(array_keys(config('reviews.defaults')))->all());
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    public function save(array $values): void
    {
        foreach (array_intersect_key($values, config('reviews.defaults')) as $k => $v) {
            ReviewSetting::updateOrCreate(['key' => $k], ['value' => $v]);
        }
        $this->all = null;
    }

    /** A business type with its names and experience categories; an unknown (deleted) key falls back to the last type. */
    public function businessType(?string $key): array
    {
        $types = $this->get('business_types');

        return collect($types)->firstWhere('key', $key) ?? end($types);
    }
}
