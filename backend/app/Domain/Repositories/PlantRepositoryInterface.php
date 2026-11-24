<?php

namespace App\Domain\Repositories;

use App\Domain\ValueObjects\UserId;

interface PlantRepositoryInterface
{
    public function existsInScope(UserId $userId, int $plantId): bool;

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function createOrchidPlant(UserId $userId, array $attributes): array;

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>|null
     */
    public function updateOrchidIdentity(UserId $userId, int $plantId, array $attributes): ?array;

    /** @return list<array<string, mixed>> */
    public function searchOrchidPlants(UserId $userId, string $name): array;
}
