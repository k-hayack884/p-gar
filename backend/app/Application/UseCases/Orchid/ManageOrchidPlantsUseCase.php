<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\Repositories\PlantRepositoryInterface;
use App\Domain\Repositories\ZoneRepositoryInterface;
use App\Domain\ValueObjects\OrchidPlant;
use App\Domain\ValueObjects\UserId;

final readonly class ManageOrchidPlantsUseCase
{
    public function __construct(
        private PlantRepositoryInterface $plants,
        private ZoneRepositoryInterface $zones,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(UserId $userId, int $zoneId, array $data): array
    {
        if (! $this->zones->existsOrchidZoneInScope($userId, $zoneId)) {
            throw new NotFoundInScopeException('Zone was not found in the current user scope.');
        }

        $data['category'] ??= OrchidPlant::UNIDENTIFIED;

        return $this->plants->createOrchidPlant($userId, ['zone_id' => $zoneId] + $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function identify(UserId $userId, int $plantId, array $data): array
    {
        return $this->plants->updateOrchidIdentity($userId, $plantId, $data)
            ?? throw new NotFoundInScopeException('Plant was not found in the current user scope.');
    }

    /** @return list<array<string, mixed>> */
    public function search(UserId $userId, string $name): array
    {
        return $this->plants->searchOrchidPlants($userId, $name);
    }
}
