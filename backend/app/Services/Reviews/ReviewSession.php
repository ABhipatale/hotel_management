<?php

namespace App\Services\Reviews;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A signed pass handed out with each public review page (instead of a third-party CAPTCHA). AI drafts and click counts need one, so a
 * script cannot simply hammer the endpoint: the pass is tied to one business, ends after two hours, allows a few drafts, and before the
 * first draft the phone must have solved a small puzzle. It holds nothing about the visitor.
 */
class ReviewSession
{
    public function issue(int $companyId, string $channel, ?int $cardId = null): string
    {
        $body = rtrim(strtr(base64_encode(json_encode(['c' => $companyId, 's' => $channel, 'k' => $cardId, 't' => now()->timestamp, 'n' => Str::random(12)])), '+/', '-_'), '=');

        return $body.'.'.$this->sign($body);
    }

    /** @return array{c: int, s: string, k: ?int, t: int, n: string}|null null = forged, too old, or for another business */
    public function read(?string $token, int $companyId): ?array
    {
        [$body, $sig] = array_pad(explode('.', (string) $token, 2), 2, '');
        if ($body === '' || ! hash_equals($this->sign($body), $sig)) {
            return null;
        }
        $d = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);

        return is_array($d) && $d['c'] === $companyId && $d['t'] > now()->timestamp - config('reviews.session_ttl_min') * 60 ? $d : null;
    }

    /** The puzzle: sha256("<pass>:<answer>") must start with N zero bits. */
    public function solved(string $token, mixed $answer): bool
    {
        $bits = config('reviews.pow_bits');
        if ($bits <= 0) {
            return true;
        }
        if (! is_scalar($answer) || strlen((string) $answer) > 20) {
            return false;
        }
        $hash = hash('sha256', $token.':'.$answer, true);
        for ($i = 0; $i < $bits; $i++) {
            if (ord($hash[$i >> 3]) & (0x80 >> ($i & 7))) {
                return false;
            }
        }

        return true;
    }

    /** One draft at a time per pass, and only a few in total. Returns the reason it is refused, or null. */
    public function takeDraft(array $pass): ?string
    {
        if (! Cache::add("reviews:busy:{$pass['n']}", 1, 60)) {
            return 'duplicate';
        }
        $key = "reviews:drafts:{$pass['n']}";
        Cache::add($key, 0, config('reviews.session_ttl_min') * 60);
        if (Cache::increment($key) > config('reviews.session_generations')) {
            $this->draftDone($pass);

            return 'session_limit';
        }

        return null;
    }

    public function draftDone(array $pass): void
    {
        Cache::forget("reviews:busy:{$pass['n']}");
    }

    /** True only the first time (used so that a double tap or a page refresh is counted once). */
    public static function firstTime(string $what, int $minutes): bool
    {
        return Cache::add('reviews:once:'.hash('sha256', $what), 1, $minutes * 60);
    }

    private function sign(string $body): string
    {
        return hash_hmac('sha256', 'review-session|'.$body, (string) config('app.key'));
    }
}
