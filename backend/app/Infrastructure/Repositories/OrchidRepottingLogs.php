<?php

namespace App\Infrastructure\Repositories;

use App\Domain\ValueObjects\ImageableType;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\WorkLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class OrchidRepottingLogs
{
    public function __construct(private OrchidConditionEpochs $epochs) {}

    /** @param array<string, mixed> $attributes */
    public function record(UserId $user, int $plantId, array $attributes): WorkLog
    {
        return DB::transaction(function () use ($user, $plantId, $attributes): WorkLog {
            $plants = Plant::orchidQuery()->where('user_id', $user->value)->whereKey($plantId);
            $plants->lockForUpdate();
            $plant = $plants->firstOrFail();
            $record = WorkLog::query()->create([
                'user_id' => $user->value,
                'loggable_type' => ImageableType::Plant->value,
                'loggable_id' => $plantId,
                'work_type' => 'repotting',
            ] + $attributes);
            $this->epochs->record($plant, $attributes['worked_at']);

            return $record;
        });
    }

    /** @return Builder<WorkLog> */
    public function forPlant(UserId $user, int $plantId): Builder
    {
        return WorkLog::query()->where([
            'user_id' => $user->value,
            'loggable_type' => ImageableType::Plant->value,
            'loggable_id' => $plantId,
            'work_type' => 'repotting',
        ]);
    }
}
