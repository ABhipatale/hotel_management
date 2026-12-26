<?php

namespace App\Services\Reviews\Ai;

/** One AI service. To add another: implement this, register its driver in ReviewGenerationService::driver() and list it in config/reviews.php. */
interface AiProviderInterface
{
    /** @throws AiException */
    public function generate(string $system, string $input, int $maxTokens, int $timeout): AiResult;
}
