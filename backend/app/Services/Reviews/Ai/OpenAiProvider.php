<?php

namespace App\Services\Reviews\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Any service with the OpenAI "chat completions" format: OpenAI, OpenRouter and compatible ones. */
class OpenAiProvider implements AiProviderInterface
{
    public function __construct(private string $baseUrl, private string $key, private string $model, private string $tokenField = 'max_tokens')
    {
    }

    public function generate(string $system, string $input, int $maxTokens, int $timeout): AiResult
    {
        try {
            $r = Http::withToken($this->key)->acceptJson()->timeout($timeout)->connectTimeout(min(5, $timeout))
                ->post($this->baseUrl.'/chat/completions', [
                    'model' => $this->model,
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $input]],
                    $this->tokenField => $maxTokens,
                ]);
        } catch (ConnectionException $e) {
            throw AiException::fromConnection($e);
        }
        if ($r->failed()) {
            throw AiException::fromResponse($r);
        }

        $in = (int) $r->json('usage.prompt_tokens');
        $out = (int) $r->json('usage.completion_tokens');
        $finish = $r->json('choices.0.finish_reason');
        if ($finish === 'content_filter') {
            throw new AiException('blocked', $in, $out);
        }
        if ($finish === 'length') {
            throw new AiException('cut_off', $in, $out);
        }
        $text = $r->json('choices.0.message.content');
        if (! is_string($text) || trim($text) === '') {
            throw new AiException('empty', $in, $out);
        }

        return new AiResult($text, $in, $out);
    }
}
