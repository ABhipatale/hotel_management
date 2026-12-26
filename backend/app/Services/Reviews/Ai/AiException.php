<?php

namespace App\Services\Reviews\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/** Carries a short code only. The provider's message is dropped on purpose: it can repeat the request (the customer's words). */
class AiException extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $inputTokens = 0, public readonly int $outputTokens = 0)
    {
        parent::__construct('AI provider: '.$reason);
    }

    public static function fromConnection(ConnectionException $e): self
    {
        return new self(preg_match('/timed? ?out|cURL error 28/i', $e->getMessage()) ? 'timeout' : 'network');
    }

    public static function fromResponse(Response $r): self
    {
        // Google answers a wrong key with 400 + reason API_KEY_INVALID (not 401)
        $badKey = $r->status() === 401 || collect((array) $r->json('error.details'))->contains(fn ($d) => is_array($d) && ($d['reason'] ?? '') === 'API_KEY_INVALID');

        return new self(match (true) {
            $badKey => 'invalid_key',
            $r->status() === 402 => 'billing',
            $r->status() === 403 => 'forbidden',
            $r->status() === 404 => 'model_unavailable',
            $r->status() === 429 => 'rate_limited',
            $r->status() === 408 || $r->status() === 504 => 'timeout',
            $r->serverError() => 'provider_error',
            default => 'bad_request',
        });
    }
}
