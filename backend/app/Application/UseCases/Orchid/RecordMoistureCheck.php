<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\Plant;
use App\Support\JapanTime;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class RecordMoistureCheck
{
    public const WET = 'まだ湿っていた';

    /** @return array{record: Observation|null, created: bool} */
    public function execute(UserId $owner, int $plantId, string $uuid): array
    {
        $uuid = strtolower($uuid);

        try {
            return DB::transaction(function () use ($owner, $plantId, $uuid): array {
                $plant = Plant::orchidQuery()->where('user_id', $owner->value)
                    ->lockForUpdate()->find($plantId);
                if ($plant === null) {
                    throw new NotFoundInScopeException;
                }

                $record = Observation::query()->create([
                    'plant_id' => $plantId,
                    'client_uuid' => $uuid,
                    'observed_at' => now(JapanTime::TIMEZONE)->toDateTimeString(),
                    'pot_dryness' => self::WET,
                ]);

                return ['record' => $record, 'created' => true];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            // The failed insert has rolled back. Avoid upgrading duplicate-key locks
            // to an exclusive lock while other requests are checking the same UUID.
            $existing = Observation::query()->useWritePdo()->where('client_uuid', $uuid)->first();
            if ($existing === null) {
                throw $exception;
            }

            $matches = (int) $existing->getAttribute('plant_id') === $plantId
                && $existing->getAttribute('pot_dryness') === self::WET
                && $existing->getAttribute('new_growth') === null
                && $existing->getAttribute('flowering') === null
                && $existing->getAttribute('medium_degradation') === null;

            return ['record' => $matches ? $existing : null, 'created' => false];
        }
    }
}
