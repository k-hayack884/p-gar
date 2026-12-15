<?php

namespace Tests\Unit\Domain;

use App\Domain\Orchid\TemperatureAlertRules;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class TemperatureAlertRulesTest extends TestCase
{
    private DateTimeImmutable $now;

    private TemperatureAlertRules $rules;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-15T20:00:00+09:00');
        $this->rules = new TemperatureAlertRules;
    }

    public function test_cold_danger_includes_the_documented_threshold_and_excludes_the_adjusted_boundary(): void
    {
        $result = $this->evaluate('cattleya', [0 => 10, 1 => 11.9, 2 => 12]);

        self::assertSame(['danger', 'danger'], array_column($result['candidates'], 'level'));
        self::assertSame('2026-12-15T21:00:00+09:00', $result['candidates'][1]['window_start']);
    }

    public function test_heat_danger_is_inclusive_and_caution_stays_out_of_alert_windows(): void
    {
        $result = $this->evaluate('phalaenopsis', [0 => 32, 1 => 34.9, 2 => 35]);
        self::assertSame(['caution', 'caution', 'danger'], array_column($result['candidates'], 'level'));
        $windows = $this->rules->toAlertWindows([$result])['windows'];
        self::assertCount(1, $windows);
        self::assertNull($result['candidates'][2]['note']);
        self::assertSame([], $result['candidates'][2]['reason_codes']);
        self::assertSame('2026-12-15T22:00:00+09:00', $windows[0]['window_start']);
    }

    public function test_missing_hours_are_held_without_discarding_a_valid_danger_hour(): void
    {
        $result = $this->evaluate('cattleya', [0 => 8, 1 => null, 3 => 22]);
        self::assertCount(1, $result['candidates']);
        self::assertSame([['hours_missing']], array_column($result['held'], 'reason_codes'));
        self::assertSame([['forecast_missing']], array_column($this->evaluate('cattleya', [])['held'], 'reason_codes'));
        self::assertSame([['hours_missing']], array_column($this->evaluate('cattleya', [0 => 22, 2 => 22])['held'], 'reason_codes'));
    }

    public function test_windows_merge_across_midnight_and_a_three_hour_gap_but_not_four(): void
    {
        $first = $this->evaluate('cattleya', [3 => 8], placementId: 1);
        $second = $this->evaluate('cattleya', [7 => 8, 12 => 8], placementId: 2);
        $windows = $this->rules->toAlertWindows([$second, $first])['windows'];

        self::assertCount(2, $windows);
        self::assertSame('2026-12-15', $windows[0]['due_on']);
        self::assertSame('2026-12-15T23:00:00+09:00', $windows[0]['window_start']);
        self::assertSame('2026-12-16T04:00:00+09:00', $windows[0]['window_end']);
        self::assertSame(['hour-3', 'hour-7'], array_values(array_filter(
            $windows[0]['evidence_refs'], static fn (string $ref): bool => str_starts_with($ref, 'hour-'),
        )));
        self::assertSame('2026-12-16T08:00:00+09:00', $windows[1]['window_start']);
    }

    public function test_overlapping_windows_extend_to_the_maximum_end_and_keep_site_and_kind(): void
    {
        $first = $this->evaluate('cattleya', [0 => 8, 4 => 8, 5 => 8]);
        $overlap = $this->evaluate('cattleya', [4 => 8, 5 => 40], placementId: 2);
        $otherSite = $this->evaluate('cattleya', [5 => 8], siteId: 2);
        $windows = $this->rules->toAlertWindows([$first, $overlap, $otherSite])['windows'];

        self::assertCount(3, $windows);
        self::assertSame(['cold', 'heat', 'cold'], array_column($windows, 'kind'));
        self::assertSame([1, 1, 2], array_column($windows, 'site_id'));
        self::assertSame('2026-12-16T02:00:00+09:00', $windows[0]['window_end']);
    }

    public function test_indoor_is_excluded(): void
    {
        self::assertSame(['candidates' => [], 'held' => []], $this->evaluate('cattleya', [0 => 0, 1 => 40], outdoor: 'indoor'));
    }

    public function test_nobile_has_danger_at_five_degrees_and_no_caution(): void
    {
        $result = $this->evaluate('dendrobium_nobile', [0 => 5, 1 => 7, 2 => 9]);
        self::assertSame(['danger'], array_column($result['candidates'], 'level'));
        self::assertSame('2026-12-15T20:00:00+09:00', $result['candidates'][0]['window_start']);
    }

    public function test_partial_sun_produces_cold_and_heat_danger_candidates(): void
    {
        $result = $this->evaluate('cattleya', [3 => 8, 4 => 35], outdoor: 'outdoor_part_sun');

        self::assertSame(['cold', 'heat'], array_column($result['candidates'], 'kind'));
        self::assertSame(['danger', 'danger'], array_column($result['candidates'], 'level'));
        self::assertSame('2026-12-16T00:00:00+09:00', $result['candidates'][1]['window_start']);
    }

    public function test_heat_fallback_starts_at_38_and_includes_the_source_note(): void
    {
        $result = $this->evaluate('paphiopedilum', [0 => 37.9, 1 => 38]);
        self::assertSame(['danger'], array_column($result['candidates'], 'level'));
        self::assertSame('2026-12-15T21:00:00+09:00', $result['candidates'][0]['window_start']);
        self::assertSame('数値の資料なし', $result['candidates'][0]['note']);
        self::assertSame(['no_numerical_source'], $result['candidates'][0]['reason_codes']);

        $window = $this->rules->toAlertWindows([$result])['windows'][0];
        self::assertSame('数値の資料なし', $window['note']);
        self::assertSame(['no_numerical_source'], $window['reason_codes']);
    }

    public function test_lycaste_uses_table_caution_and_annotated_fallback_danger(): void
    {
        $result = $this->evaluate('lycaste', [0 => 37.9, 1 => 38]);

        self::assertSame(['caution', 'danger'], array_column($result['candidates'], 'level'));
        self::assertNull($result['candidates'][0]['note']);
        self::assertSame([], $result['candidates'][0]['reason_codes']);
        self::assertSame('数値の資料なし', $result['candidates'][1]['note']);
        self::assertSame(['no_numerical_source'], $result['candidates'][1]['reason_codes']);
        self::assertSame('JOGA (caution)', $result['candidates'][0]['threshold_source']);
        self::assertSame('AOS general guidance', $result['candidates'][1]['threshold_source']);

        $window = $this->rules->toAlertWindows([$result])['windows'][0];
        self::assertSame('数値の資料なし', $window['note']);
        self::assertSame(['no_numerical_source'], $window['reason_codes']);
    }

    public function test_forecast_is_fresh_at_exactly_three_hours(): void
    {
        self::assertCount(1, $this->evaluate('cattleya', [0 => 8], age: 10800)['candidates']);
        $stale = $this->evaluate('cattleya', [0 => 8], age: 10801);
        self::assertSame([], $stale['candidates']);
        self::assertSame([['forecast_stale']], array_column($stale['held'], 'reason_codes'));
    }

    public function test_cymbidium_heat_is_excluded_and_cold_is_evaluated(): void
    {
        $result = $this->evaluate('cymbidium', [0 => 42, 1 => 5]);
        self::assertSame(['cold'], array_column($result['candidates'], 'kind'));
        self::assertSame([], $result['held']);
    }

    public function test_missing_cold_threshold_is_held_and_zero_is_a_fixed_threshold(): void
    {
        $result = $this->evaluate('coelogyne', [0 => -5]);
        $alerts = $this->rules->toAlertWindows([$result]);
        self::assertSame([], $alerts['windows']);
        self::assertSame([['no_fixed_threshold']], array_column($alerts['held'], 'reason_codes'));
        self::assertSame(['cold'], array_column($this->evaluate('furan', [0 => 0])['candidates'], 'kind'));
    }

    public function test_other_orchid_has_no_fixed_threshold_in_either_direction(): void
    {
        $result = $this->evaluate('other_orchid', [0 => -5, 1 => 42]);
        self::assertSame([], $result['candidates']);
        self::assertSame(['cold', 'heat'], array_column($result['held'], 'kind'));
        self::assertSame([['no_fixed_threshold'], ['no_fixed_threshold']], array_column($result['held'], 'reason_codes'));
    }

    private function evaluate(
        string $category,
        array $temperatures,
        string $outdoor = 'outdoor_shade',
        int $age = 0,
        int $placementId = 1,
        int $siteId = 1,
    ): array {
        $fetched = $this->now->modify(sprintf('%d seconds', -$age));
        $hours = [];
        foreach ($temperatures as $offset => $temperature) {
            $time = $this->now->modify("+$offset hours");
            $hours[] = [
                'time' => $time,
                'valid_at' => $time,
                'fetched_at' => $fetched,
                'temperature_c' => $temperature,
                'evidence_ref' => "hour-$offset",
            ];
        }

        return $this->rules->evaluatePlacement($siteId, $placementId, $category, $outdoor, $hours, $fetched, $this->now);
    }
}
