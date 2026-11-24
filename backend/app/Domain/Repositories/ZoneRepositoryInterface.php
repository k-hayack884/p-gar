<?php

namespace App\Domain\Repositories;

use App\Domain\ValueObjects\UserId;

interface ZoneRepositoryInterface
{
    /** @return array<string, mixed> */
    public function createOrchidZone(
        UserId $userId,
        int $siteId,
        string $name,
        ?string $exposure,
        ?string $rainExposure,
        ?int $shadePercentage,
        ?string $windExposure,
    ): array;

    public function existsOrchidZoneInScope(UserId $userId, int $zoneId): bool;

    public function existsInScope(UserId $userId, int $zoneId): bool;
}
