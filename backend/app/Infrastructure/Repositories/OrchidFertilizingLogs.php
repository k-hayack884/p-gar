<?php

namespace App\Infrastructure\Repositories;

use App\Domain\ValueObjects\ImageableType;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\WorkLog;
use Illuminate\Database\Eloquent\Builder;

final class OrchidFertilizingLogs
{
    /** @return Builder<WorkLog> */
    public function forPlant(UserId $user, int $plantId): Builder
    {
        return WorkLog::query()->where([
            'user_id' => $user->value,
            'loggable_type' => ImageableType::Plant->value,
            'loggable_id' => $plantId,
            'work_type' => 'fertilizing',
        ]);
    }
}
