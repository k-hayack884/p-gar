<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\ImageableType;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\WorkLog;
use Illuminate\Database\UniqueConstraintViolationException;

final class RecordWatering
{
    /** @return array{record: ?WorkLog, created: bool} */
    public function execute(UserId $user, int $plantId, string $workedAt, string $uuid): array
    {
        try {
            $record = WorkLog::query()->create([
                'user_id' => $user->value,
                'loggable_type' => ImageableType::Plant->value,
                'loggable_id' => $plantId,
                'work_type' => 'watering',
                'worked_at' => $workedAt,
                'client_uuid' => $uuid,
            ]);

            return ['record' => $record->refresh(), 'created' => true];
        } catch (UniqueConstraintViolationException $exception) {
            $record = WorkLog::query()->where('client_uuid', $uuid)
                ->where('user_id', $user->value)
                ->where('loggable_type', ImageableType::Plant->value)
                ->where('loggable_id', $plantId)
                ->where('work_type', 'watering')
                ->where('worked_at', $workedAt)->first();
            if ($record === null && ! WorkLog::query()->where('client_uuid', $uuid)->exists()) {
                throw $exception;
            }

            return ['record' => $record, 'created' => false];
        }
    }
}
