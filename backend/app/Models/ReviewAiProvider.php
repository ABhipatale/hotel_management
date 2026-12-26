<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReviewAiProvider extends Model
{
    protected $guarded = ['id', 'key'];
    protected $hidden = ['api_key']; // never leaves the server
    protected $casts = ['api_key' => 'encrypted', 'is_enabled' => 'boolean', 'is_paid' => 'boolean', 'input_price' => 'float', 'output_price' => 'float', 'last_error_at' => 'datetime', 'last_ok_at' => 'datetime'];

    public function settings(): array
    {
        return config("reviews.providers.{$this->key}") ?? [];
    }

    public function secret(): ?string
    {
        try {
            $own = $this->api_key;
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            $own = null; // APP_KEY was changed: the saved key cannot be read any more
        }

        return $own ?: ($this->settings()['key'] ?? null) ?: null;
    }

    public function modelName(): ?string
    {
        return $this->model ?: ($this->settings()['model'] ?? null) ?: null;
    }

    public function isConfigured(): bool
    {
        return $this->settings() && $this->secret() && $this->modelName();
    }

    /** Safe to show in the admin panel. */
    public function summary(): array
    {
        return $this->only('id', 'key', 'is_enabled', 'is_paid', 'priority', 'input_price', 'output_price', 'last_error', 'last_error_at', 'last_ok_at') + [
            'name' => $this->settings()['name'] ?? $this->key,
            'model' => $this->modelName(),
            'model_source' => $this->model ? 'panel' : ($this->modelName() ? 'env' : null),
            'key_source' => $this->getRawOriginal('api_key') ? 'panel' : (($this->settings()['key'] ?? null) ? 'env' : null),
            'configured' => $this->isConfigured(),
        ];
    }
}
