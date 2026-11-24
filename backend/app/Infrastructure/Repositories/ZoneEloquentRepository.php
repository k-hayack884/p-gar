<?php

namespace App\Infrastructure\Repositories;

use App\Domain\Repositories\ZoneRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Zone;
use App\Infrastructure\Repositories\Concerns\ScopesByOwnUser;

final class ZoneEloquentRepository implements ZoneRepositoryInterface
{
    /** @use ScopesByOwnUser<Zone> */
    use ScopesByOwnUser;

    /** @return array<string, mixed> */
    public function createOrchidZone(
        UserId $userId,
        int $siteId,
        string $name,
        ?string $exposure,
        ?string $rainExposure,
        ?int $shadePercentage,
        ?string $windExposure,
    ): array {
        return Zone::query()->create([
            'user_id' => $userId->value,
            'site_id' => $siteId,
            'name' => $name,
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE,
            'exposure' => $exposure,
            'rain_exposure' => $rainExposure,
            'shade_percentage' => $shadePercentage,
            'wind_exposure' => $windExposure,
        ])->toArray();
    }

    public function existsOrchidZoneInScope(UserId $userId, int $zoneId): bool
    {
        return $this->scopeByOwnUser(Zone::query(), $userId)
            ->whereKey($zoneId)
            ->where('cultivation_type', Zone::ORCHID_CULTIVATION_TYPE)
            ->exists();
    }

    public function existsInScope(UserId $userId, int $zoneId): bool
    {
        return $this->scopeByOwnUser(Zone::query(), $userId)
            ->whereKey($zoneId)
            ->exists();
    }
}
