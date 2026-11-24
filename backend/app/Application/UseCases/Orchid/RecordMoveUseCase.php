<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Repositories\MoveEloquentRepository;

final readonly class RecordMoveUseCase
{
    public function __construct(private MoveEloquentRepository $records) {}

    public function execute(UserId $userId, int $plantId, array $attributes): array
    {
        return $this->records->create($userId, $plantId, $attributes);
    }
}
