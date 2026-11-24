<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\Repositories\SiteRepositoryInterface;
use App\Domain\Repositories\ZoneRepositoryInterface;
use App\Domain\ValueObjects\UserId;

final readonly class CreateZoneUseCase
{
    public function __construct(
        private SiteRepositoryInterface $sites,
        private ZoneRepositoryInterface $zones,
    ) {}

    /** @return array<string, mixed> */
    public function execute(
        UserId $userId,
        int $siteId,
        string $name,
        ?string $exposure,
        ?string $rainExposure,
        ?int $shadePercentage,
        ?string $windExposure,
    ): array {
        if (! $this->sites->existsInScope($userId, $siteId)) {
            throw new NotFoundInScopeException('Site was not found in the current user scope.');
        }

        return $this->zones->createOrchidZone(
            $userId,
            $siteId,
            $name,
            $exposure,
            $rainExposure,
            $shadePercentage,
            $windExposure,
        );
    }
}
