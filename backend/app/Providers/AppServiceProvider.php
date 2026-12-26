<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Services\Reviews\ReviewConfig::class);
        $this->app->scoped(\App\Services\Reviews\ReviewAccess::class);
    }

    public function boot(): void
    {
        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip().'|'.strtolower((string) $r->input('email'))));
        RateLimiter::for('public-menu', fn (Request $r) => Limit::perMinute(60)->by($r->ip()));
        // NFC & AI reviews (public, no login). Limits are per address: a restaurant's Wi-Fi is one address for all its guests.
        RateLimiter::for('reviews', fn (Request $r) => Limit::perMinute(60)->by('rv|'.$r->ip()));
        RateLimiter::for('reviews-find', fn (Request $r) => Limit::perMinute(30)->by('rvf|'.$r->ip()));
        RateLimiter::for('reviews-ai', fn (Request $r) => [Limit::perMinute(8)->by('rva|'.$r->ip()), Limit::perHour(60)->by('rvah|'.$r->ip())]);
        RateLimiter::for('public-order', fn (Request $r) => Limit::perMinute(10)->by($r->ip().'|'.$r->route('token')));
        // per device (token), not per person: several tablets on one shared login must not block each other
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(240)->by($r->user()?->currentAccessToken()?->id ? 'tok'.$r->user()->currentAccessToken()->id : ($r->user()?->id ?: $r->ip())));
    }
}
