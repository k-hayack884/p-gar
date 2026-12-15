<?php

namespace App\Domain\Orchid;

use DateTimeImmutable;
use DateTimeZone;

final class TemperatureAlertRules
{
    private const HOUR = 3600;

    /**
     * Each reading covers the hour starting at time. Timestamps denote instants.
     *
     * @param  list<array{time: DateTimeImmutable, valid_at: DateTimeImmutable, fetched_at: DateTimeImmutable, temperature_c: float|null, evidence_ref: string}>  $hours
     * @return array{candidates: list<array>, held: list<array>}
     */
    public function evaluatePlacement(
        int $siteId,
        int $placementId,
        string $category,
        string $outdoorType,
        array $hours,
        ?DateTimeImmutable $lastSuccessfulFetch,
        DateTimeImmutable $now,
    ): array {
        $result = ['candidates' => [], 'held' => []];
        if (! in_array($outdoorType, ['outdoor_shade', 'outdoor_part_sun'], true)) {
            return $result;
        }

        $identity = ['site_id' => $siteId, 'placement_id' => $placementId];
        if ($lastSuccessfulFetch === null) {
            $result['held'][] = $identity + ['reason_codes' => ['forecast_missing']];

            return $result;
        }
        $age = $now->getTimestamp() - $lastSuccessfulFetch->getTimestamp();
        if ($age < 0 || $age > 3 * self::HOUR) {
            $result['held'][] = $identity + ['reason_codes' => ['forecast_stale']];

            return $result;
        }

        $readings = [];
        foreach ($hours as $hour) {
            $start = $hour['time']->getTimestamp();
            if ($start + self::HOUR <= $now->getTimestamp() || $hour['fetched_at'] > $lastSuccessfulFetch) {
                continue;
            }
            $previous = $readings[$start] ?? null;
            if ($previous === null
                || [$hour['fetched_at'], $hour['valid_at'], $hour['evidence_ref']]
                    > [$previous['fetched_at'], $previous['valid_at'], $previous['evidence_ref']]) {
                $readings[$start] = $hour;
            }
        }
        if ($readings === []) {
            $result['held'][] = $identity + ['reason_codes' => ['forecast_missing']];

            return $result;
        }

        ksort($readings, SORT_NUMERIC);
        $noThreshold = [null, null, null, null];
        $cold = TemperatureAlertThresholds::COLD[$category] ?? null;
        $thresholds = ['cold' => $cold ?? $noThreshold];
        $usesHeatFallback = false;
        if ($category !== 'cymbidium') {
            $heat = TemperatureAlertThresholds::HEAT[$category] ?? $noThreshold;
            $usesHeatFallback = $heat[1] === null && $cold !== null && $category !== 'other_orchid';
            if ($usesHeatFallback) {
                $heat[1] = TemperatureAlertThresholds::HEAT_FALLBACK[1];
            }
            $thresholds['heat'] = $heat;
        }
        foreach ($thresholds as $kind => [, $danger]) {
            if ($danger === null) {
                $result['held'][] = $identity + ['kind' => $kind, 'reason_codes' => ['no_fixed_threshold']];
            }
        }
        $previousStart = null;
        foreach ($readings as $start => $hour) {
            if (($previousStart !== null && $start - $previousStart > self::HOUR)
                || $hour['temperature_c'] === null || ! is_finite($hour['temperature_c'])) {
                $hold = $identity + ['reason_codes' => ['hours_missing']];
                if (! in_array($hold, $result['held'], true)) {
                    $result['held'][] = $hold;
                }
            }
            $previousStart = $start;
            if ($hour['temperature_c'] === null || ! is_finite($hour['temperature_c'])) {
                continue;
            }
            foreach ($thresholds as $kind => [$caution, $danger, $source, $confidence]) {
                $temperature = $hour['temperature_c'];
                $dangerous = $danger !== null && ($kind === 'cold' ? $temperature < $danger + 2 : $temperature >= $danger);
                $cautionary = $caution !== null && ($kind === 'cold' ? $temperature < $caution : $temperature >= $caution);
                if (! $dangerous && ! $cautionary) {
                    continue;
                }
                $fallback = $kind === 'heat' && $usesHeatFallback && $dangerous;
                if ($fallback) {
                    [, , $source, $confidence] = TemperatureAlertThresholds::HEAT_FALLBACK;
                }
                $result['candidates'][] = $identity + [
                    'kind' => $kind,
                    'level' => $dangerous ? 'danger' : 'caution',
                    'window_start' => $this->jst($start),
                    'window_end' => $this->jst($start + self::HOUR),
                    'evidence_refs' => [$hour['evidence_ref'], TemperatureAlertThresholds::SOURCE.'#'.$kind.':'.$category],
                    'reason_codes' => $fallback ? ['no_numerical_source'] : [],
                    'note' => $fallback ? '数値の資料なし' : null,
                    'threshold_source' => $source,
                    'threshold_confidence' => $confidence,
                ];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{candidates: list<array>, held: list<array>}>  $placements  One user's results
     * @return array{windows: list<array>, held: list<array>}
     */
    public function toAlertWindows(array $placements): array
    {
        $groups = [];
        $held = [];
        foreach ($placements as $placement) {
            array_push($held, ...$placement['held']);
            foreach ($placement['candidates'] as $candidate) {
                if ($candidate['level'] === 'danger') {
                    $groups[$candidate['site_id']][$candidate['kind']][] = $candidate;
                }
            }
        }

        $windows = [];
        foreach ($groups as $byKind) {
            foreach ($byKind as $candidates) {
                usort($candidates, static fn (array $a, array $b): int => $a['window_start'] <=> $b['window_start']);
                $window = null;
                foreach ($candidates as $candidate) {
                    $start = new DateTimeImmutable($candidate['window_start']);
                    if ($window === null || $start->getTimestamp() - (new DateTimeImmutable($window['window_end']))->getTimestamp() > 3 * self::HOUR) {
                        if ($window !== null) {
                            $windows[] = $window;
                        }
                        $window = array_intersect_key($candidate, array_flip([
                            'site_id', 'kind', 'level', 'window_start', 'window_end', 'evidence_refs', 'reason_codes', 'note',
                        ])) + [
                            'due_on' => $start->format('Y-m-d'),
                            'decision_source' => 'rule',
                            'rule_version' => TemperatureAlertThresholds::VERSION,
                            'model_version' => null,
                            'prompt_version' => null,
                        ];

                        continue;
                    }

                    $window['window_end'] = max($window['window_end'], $candidate['window_end']);
                    foreach (['evidence_refs', 'reason_codes'] as $field) {
                        $window[$field] = array_values(array_unique([...$window[$field], ...$candidate[$field]]));
                    }
                    $window['note'] ??= $candidate['note'];
                }
                if ($window !== null) {
                    $windows[] = $window;
                }
            }
        }

        return ['windows' => $windows, 'held' => $held];
    }

    private function jst(int $timestamp): string
    {
        return (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format(DATE_ATOM);
    }
}
