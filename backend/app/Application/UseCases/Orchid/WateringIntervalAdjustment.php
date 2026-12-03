<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\ImageableType;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Models\Zone;
use App\Support\JapanTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final class WateringIntervalAdjustment
{
    public const DRY_TERMS = ['乾いた', '乾いている', '鉢の中心が乾いた', '鉢の中心が乾いている'];

    /** @return array{next_check_on: string, evidence: array<string, mixed>}|null */
    public function calculate(int $userId, int $plantId, ?string $category, ?string $lastWatering, CarbonInterface $now, ?CareProposalInputs $inputs = null): ?array
    {
        if ($category === null || $lastWatering === null) {
            return null;
        }

        $baselines = json_decode(File::get(resource_path('data/orchid-watering-intervals.json')), true, flags: JSON_THROW_ON_ERROR);
        $baseline = $baselines[$category]['interval_days'] ?? null;
        if ($baseline === null) {
            return null;
        }

        $epochs = $inputs !== null ? $inputs->epochs($plantId) : DB::table('orchid_condition_epochs')->where('plant_id', $plantId)
            ->where('started_at', '<=', $now)->orderByDesc('started_at')->get();
        $epochAt = static function (string $time) use ($epochs): ?object {
            $epoch = $epochs->first(static fn (object $row): bool => $row->started_at <= $time);

            return $epoch !== null && $epoch->started_at < $time && $epoch->certain ? $epoch : null;
        };

        $epoch = $epochAt($lastWatering);
        if ($epoch === null || $epoch->version !== $epochs->first()?->version || $epoch->zone_id === null
            || ($inputs !== null ? $inputs->zone($epoch->zone_id) : Zone::query()->where('user_id', $userId)->find($epoch->zone_id))?->getAttribute('exposure') !== 'indoor') {
            return null;
        }

        $waterings = $inputs !== null ? $inputs->logs($plantId, 'watering')
            ->pluck('worked_at')->filter(static fn (string $time): bool => $time >= $epoch->started_at)
            ->unique()->sort()->values()->all() : WorkLog::query()->where('user_id', $userId)
            ->where('loggable_type', ImageableType::Plant->value)->where('loggable_id', $plantId)
            ->where('work_type', 'watering')->whereBetween('worked_at', [$epoch->started_at, $now])
            ->groupBy('worked_at')->orderBy('worked_at')->pluck('worked_at')->all();
        $observations = $inputs !== null ? $inputs->observations($plantId)
            ->filter(static fn (Observation $row): bool => $row->getAttribute('observed_at') >= $epoch->started_at && $row->getAttribute('pot_dryness') !== null)
            ->sortBy('observed_at') : Observation::query()->toBase()->where('plant_id', $plantId)
            ->whereBetween('observed_at', [$epoch->started_at, $now])->whereNotNull('pot_dryness')
            ->orderBy('observed_at')->get(['observed_at', 'pot_dryness']);
        $dryTimes = [];
        foreach ($observations as $observation) {
            if (in_array(self::normalizeTerm($observation->pot_dryness), self::DRY_TERMS, true)) {
                $dryTimes[] = $observation->observed_at;
            }
        }

        $samples = [];
        $excluded = [];
        $dryIndex = 0;
        foreach ($waterings as $index => $wateredAt) {
            while (isset($dryTimes[$dryIndex]) && $dryTimes[$dryIndex] < $wateredAt) {
                $dryIndex++;
            }
            $dryAt = $dryTimes[$dryIndex] ?? null;
            $nextWatering = $waterings[$index + 1] ?? null;
            $reason = match (true) {
                $dryAt === $wateredAt, $dryAt !== null && $dryAt === $nextWatering => 'same_timestamp',
                $dryAt === null, $nextWatering !== null && $dryAt > $nextWatering => 'no_dry_observation',
                $epochAt($wateredAt)?->version !== $epoch->version,
                $epochAt($dryAt)?->version !== $epoch->version => 'different_or_unknown_epoch',
                default => null,
            };
            if ($reason !== null) {
                $excluded[$reason] = ($excluded[$reason] ?? 0) + 1;

                continue;
            }

            $samples[] = [
                'watered_at' => $wateredAt,
                'dry_at' => $dryAt,
                'days' => self::jstDate($wateredAt)->diffInDays(self::jstDate($dryAt)),
            ];
        }

        $samples = array_slice($samples, -5);
        $count = count($samples);
        if ($count < 3) {
            return null;
        }

        $days = array_column($samples, 'days');
        sort($days, SORT_NUMERIC);
        $median = ($days[intdiv($count - 1, 2)] + $days[intdiv($count, 2)]) / 2;
        $interval = self::clamp($median, ...self::bounds($baseline));
        if ($interval === null) {
            return null;
        }

        return [
            'next_check_on' => max($now->toDateString(), self::jstDate($lastWatering)->addDays($interval)->toDateString()),
            'evidence' => [
                'rule_version' => 'interval-v1',
                'sample_count' => $count,
                'median_days' => $median,
                'baseline_days' => $baseline,
                'interval_days' => $interval,
                'epoch_version' => (int) $epoch->version,
                'period' => ['from' => $samples[0]['watered_at'], 'to' => $samples[$count - 1]['dry_at']],
                'excluded_count' => array_sum($excluded),
                'excluded_reasons' => $excluded,
            ],
        ];
    }

    public static function normalizeTerm(?string $value): string
    {
        return preg_replace('/\A[\s\x00\x{3000}]+|[\s\x00\x{3000}]+\z/u', '', $value ?? '') ?? '';
    }

    /** @return array{int, int} */
    public static function bounds(float $baseline): array
    {
        return [max(1, (int) ceil(0.5 * $baseline)), max(1, (int) floor(1.5 * $baseline))];
    }

    public static function clamp(float $median, int $lower, int $upper): ?int
    {
        return $lower > $upper ? null : min($upper, max($lower, (int) round($median)));
    }

    private static function jstDate(string $timestamp): CarbonImmutable
    {
        return CarbonImmutable::parse($timestamp, JapanTime::TIMEZONE)->startOfDay();
    }
}
