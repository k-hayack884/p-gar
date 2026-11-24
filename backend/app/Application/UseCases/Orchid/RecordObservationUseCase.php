<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Repositories\ObservationEloquentRepository;

final readonly class RecordObservationUseCase
{
    public function __construct(private ObservationEloquentRepository $records) {}

    public function execute(UserId $userId, int $plantId, array $attributes): array
    {
        return $this->records->create($userId, $plantId, $attributes);
    }
}
