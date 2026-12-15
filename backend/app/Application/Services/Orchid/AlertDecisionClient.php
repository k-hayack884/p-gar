<?php

namespace App\Application\Services\Orchid;

interface AlertDecisionClient
{
    public const DECISIONS = ['notify', 'decline', 'hold'];

    public const URGENCIES = ['high', 'medium', 'low'];

    /**
     * Judge a rule candidate using only its supplied evidence.
     *
     * @param  array{evidence_refs?: list<string>, ...<string, mixed>}  $candidate
     * @return array{
     *     decision: 'notify'|'decline'|'hold',
     *     urgency: 'high'|'medium'|'low'|null,
     *     reason_codes: list<string>,
     *     evidence_refs: list<string>,
     *     model_version: string|null,
     *     prompt_version: string|null
     * }
     */
    public function decide(array $candidate): array;
}
