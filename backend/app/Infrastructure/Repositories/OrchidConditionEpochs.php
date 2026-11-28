<?php

namespace App\Infrastructure\Repositories;

use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Zone;
use App\Support\JapanTime;
use Illuminate\Support\Facades\DB;

final class OrchidConditionEpochs
{
    /**
     * Call inside the plant transaction, while holding its row lock or immediately after inserting it.
     * Versions track recording order. Interval membership follows started_at.
     */
    public function record(Plant $plant, string $startedAt, bool $registration = false, ?Zone $destination = null): void
    {
        $epochs = DB::table('orchid_condition_epochs')->where('plant_id', $plant->getKey());
        $previous = (clone $epochs)->where('started_at', '<', $startedAt)
            ->orderByDesc('started_at')->first(['started_at']);
        $sameTime = (clone $epochs)->where('started_at', $startedAt);
        $overlap = (clone $epochs)->where('started_at', '>', $startedAt)->exists();
        $tie = $sameTime->exists();

        if ($overlap && ! $tie && $previous !== null) {
            (clone $epochs)->where('started_at', $previous->started_at)->update(['certain' => false]);
        }
        if ($tie) {
            $sameTime->update(['certain' => false]);
        }

        $zone = $destination ?? Zone::query()->where('user_id', $plant->getAttribute('user_id'))
            ->find($plant->getAttribute('zone_id'));
        $now = now(JapanTime::TIMEZONE);
        $registeredAt = $plant->created_at->copy()->setTimezone(JapanTime::TIMEZONE)->toDateTimeString();
        $certain = $registration || (! $overlap && ! $tie && $zone !== null
            && $startedAt >= $registeredAt && str_starts_with($startedAt, $now->toDateString()) && $startedAt <= $now->toDateTimeString());

        DB::table('orchid_condition_epochs')->insert([
            'plant_id' => $plant->getKey(),
            'started_at' => $startedAt,
            'version' => (int) $epochs->max('version') + 1,
            'zone_id' => $certain ? $zone?->getKey() : null,
            'site_id' => $certain ? $zone?->getAttribute('site_id') : null,
            'pot_snapshot' => $certain ? json_encode(
                $plant->only(['pot_type', 'pot_size', 'growing_medium', 'mixed_media']),
                JSON_THROW_ON_ERROR,
            ) : null,
            'certain' => $certain,
        ]);
    }
}
