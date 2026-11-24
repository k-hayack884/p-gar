<?php

namespace App\Infrastructure\Repositories;

use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Repositories\Concerns\ScopesByOwnUser;
use Illuminate\Support\Facades\DB;

final class ObservationEloquentRepository
{
    /** @use ScopesByOwnUser<Plant> */
    use ScopesByOwnUser;

    public function create(UserId $userId, int $plantId, array $attributes): array
    {
        return DB::transaction(function () use ($userId, $plantId, $attributes): array {
            $plant = $this->scopeByOwnUser(Plant::orchidQuery(), $userId)
                ->whereKey($plantId)->lockForUpdate()->first();
            if ($plant === null) {
                throw new NotFoundInScopeException;
            }

            $record = new Observation(['plant_id' => $plantId] + $attributes);
            if (! $record->save()) {
                throw new \RuntimeException('The plant record could not be saved.');
            }

            return $record->toArray();
        });
    }
}
