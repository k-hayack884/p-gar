<?php

namespace App\Application\Services\Orchid;

interface PhotoAnalysisClient
{
    /** @return array{failure_reason: string}|array{findings: array<string, mixed>, original_response: string} */
    public function analyze(string $path): array;
}
