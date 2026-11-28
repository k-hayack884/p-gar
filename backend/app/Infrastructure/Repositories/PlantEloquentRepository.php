<?php

namespace App\Infrastructure\Repositories;

use App\Domain\Repositories\PlantRepositoryInterface;
use App\Domain\ValueObjects\OrchidName;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Repositories\Concerns\ScopesByOwnUser;
use App\Support\JapanTime;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PlantEloquentRepository implements PlantRepositoryInterface
{
    /** @use ScopesByOwnUser<Plant> */
    use ScopesByOwnUser;

    public function __construct(private OrchidConditionEpochs $epochs) {}

    public function existsInScope(UserId $userId, int $plantId): bool
    {
        return $this->scopeByOwnUser(Plant::query(), $userId)
            ->whereKey($plantId)
            ->exists();
    }

    public function createOrchidPlant(UserId $userId, array $attributes): array
    {
        return DB::transaction(function () use ($userId, $attributes): array {
            $plant = Plant::query()->create(['user_id' => $userId->value] + $attributes);
            $this->refreshSearchNames($plant);
            $this->epochs->record(
                $plant->refresh(),
                $plant->created_at->copy()->setTimezone(JapanTime::TIMEZONE)->toDateTimeString(),
                registration: true,
            );

            return $plant->refresh()->toArray();
        });
    }

    public function updateOrchidIdentity(UserId $userId, int $plantId, array $attributes): ?array
    {
        return DB::transaction(function () use ($userId, $plantId, $attributes): ?array {
            $plant = $this->scopeByOwnUser(Plant::orchidQuery(), $userId)->whereKey($plantId)->lockForUpdate()->first();
            if ($plant === null) {
                return null;
            }

            $plant->update($attributes);
            $this->refreshSearchNames($plant);

            return $plant->toArray();
        });
    }

    public function searchOrchidPlants(UserId $userId, string $name): array
    {
        return $this->scopeByOwnUser(Plant::orchidQuery(), $userId)
            ->whereExists(static function (Builder $query) use ($name): void {
                $query->selectRaw('1')->from('plant_search_names')
                    ->whereColumn('plant_search_names.plant_id', 'plants.id')
                    ->where('normalized_name', OrchidName::normalize($name));
            })
            ->orderBy('plants.id')
            ->get()->values()->toArray();
    }

    private function refreshSearchNames(Plant $plant): void
    {
        $plantId = $plant->getKey();
        $names = [
            $plant->getAttribute('name'),
            $plant->getAttribute('purchase_label'),
            $plant->getAttribute('variety'),
            $plant->getAttribute('scientific_name'),
            $plant->getAttribute('hybrid_name'),
            $plant->getAttribute('cultivation_group'),
            ...($plant->getAttribute('aliases') ?? []),
        ];

        $normalized = [];
        foreach ($names as $name) {
            if (is_string($name) && ($key = OrchidName::normalize($name)) !== '') {
                $normalized[$key] = ['plant_id' => $plantId, 'normalized_name' => $key];
            }
        }

        DB::table('plant_search_names')->where('plant_id', $plantId)->delete();
        if ($normalized !== []) {
            DB::table('plant_search_names')->insert(array_values($normalized));
        }
    }
}
