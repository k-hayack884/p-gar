<?php

namespace App\Infrastructure\Repositories;

use App\Domain\Exceptions\DuplicateMoveException;
use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Move;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Zone;
use App\Infrastructure\Repositories\Concerns\ScopesByOwnUser;
use App\Support\JapanTime;
use App\Support\WorkDateRange;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MoveEloquentRepository
{
    /** @use ScopesByOwnUser<Plant> */
    use ScopesByOwnUser;

    public function __construct(private OrchidConditionEpochs $epochs) {}

    public function create(UserId $userId, int $plantId, array $attributes): array
    {
        return DB::transaction(function () use ($userId, $plantId, $attributes): array {
            $plant = $this->scopeByOwnUser(Plant::orchidQuery(), $userId)
                ->whereKey($plantId)->lockForUpdate()->first();
            if ($plant === null) {
                throw new NotFoundInScopeException;
            }

            $zone = Zone::query()->where('user_id', $userId->value)
                ->whereKey($attributes['zone_id'])
                ->where('cultivation_type', Zone::ORCHID_CULTIVATION_TYPE)->lockForUpdate()->first();
            if ($zone === null) {
                throw new NotFoundInScopeException;
            }

            $duplicate = Move::query()->where('plant_id', $plantId)
                ->where('zone_id', $attributes['zone_id'])
                ->where('moved_at', $attributes['moved_at'])
                ->lockForUpdate()->first(['id']);
            if ($duplicate !== null) {
                throw new DuplicateMoveException;
            }

            WorkDateRange::validate($attributes['moved_at'], 'moved_at');

            $record = new Move(['plant_id' => $plantId] + $attributes);
            if (! $record->save()) {
                throw new \RuntimeException('The plant record could not be saved.');
            }

            $latestMove = Move::query()->where('plant_id', $plantId)
                ->orderByDesc('moved_at')->orderByDesc('id')->lockForUpdate()->firstOrFail();
            // Move and observation times are entered as local Japanese times.
            $movedAt = Carbon::parse($latestMove->getAttribute('moved_at'), JapanTime::TIMEZONE);
            $registeredAt = $plant->created_at->copy()->setTimezone(JapanTime::TIMEZONE);
            if (! $movedAt->lt($registeredAt)) {
                $plant->zone_id = $latestMove->zone_id;
                if (! $plant->save()) {
                    throw new \RuntimeException('The current plant location could not be saved.');
                }
            }

            $this->epochs->record($plant, $attributes['moved_at'], destination: $zone);

            return $record->toArray();
        });
    }
}
