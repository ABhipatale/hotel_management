<?php

namespace App\Services\Reviews\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Google Gemini REST API, models/{model}:generateContent. */
class GeminiProvider implements AiProviderInterface
{
    public function __construct(private string $baseUrl, private string $key, private string $model)
    {
    }

    public function generate(string $system, string $input, int $maxTokens, int $timeout): AiResult
    {
        $generation = ['maxOutputTokens' => $maxTokens, 'candidateCount' => 1];
        // Gemini 3+ Flash models think before answering and that uses up output tokens: a short draft needs the least of it
        if (preg_match('/^gemini-(\d+).*flash/', $this->model, $m) && (int) $m[1] >= 3) {
            $generation['thinkingConfig'] = ['thinkingLevel' => 'MINIMAL'];
        }

        try {
            // The key goes in a header, never in the address, so it cannot end up in a log
            $r = Http::withHeaders(['x-goog-api-key' => $this->key])->acceptJson()->timeout($timeout)->connectTimeout(min(5, $timeout))
                ->post($this->baseUrl.'/models/'.rawurlencode($this->model).':generateContent', [
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $input]]]],
                    'generationConfig' => $generation,
                ]);
        } catch (ConnectionException $e) {
            throw AiException::fromConnection($e);
        }
        if ($r->failed()) {
            throw AiException::fromResponse($r);
        }

        $in = (int) $r->json('usageMetadata.promptTokenCount');
        $out = (int) $r->json('usageMetadata.candidatesTokenCount') + (int) $r->json('usageMetadata.thoughtsTokenCount');
        $finish = $r->json('candidates.0.finishReason');
        if ($r->json('promptFeedback.blockReason') || in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION'], true)) {
            throw new AiException('blocked', $in, $out);
        }
        if ($finish === 'MAX_TOKENS') {
            throw new AiException('cut_off', $in, $out); // half a sentence is not a draft
        }
        $text = collect((array) $r->json('candidates.0.content.parts'))->reject(fn ($p) => ! empty($p['thought']))->pluck('text')->implode('');
        if (trim($text) === '') {
            throw new AiException('empty', $in, $out);
        }

        return new AiResult($text, $in, $out);
    }
}
