<?php

namespace App\Infrastructure\Repositories;

use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\MorphTarget;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Photo;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Repositories\Concerns\ScopesByOwnUser;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PhotoEloquentRepository
{
    /** @use ScopesByOwnUser<Plant> */
    use ScopesByOwnUser;

    public function create(UserId $userId, MorphTarget $target, string $subject, string $takenAt, string $path): array
    {
        return DB::transaction(function () use ($userId, $target, $subject, $takenAt, $path): array {
            $plant = $this->scopeByOwnUser(Plant::orchidQuery(), $userId)
                ->whereKey($target->id)->lockForUpdate()->first();
            if ($plant === null) {
                throw new NotFoundInScopeException;
            }

            $photo = new Photo([
                'user_id' => $userId->value,
                'imageable_type' => $target->type,
                'imageable_id' => $target->id,
                'subject' => $subject,
                'taken_at' => $takenAt,
                'path' => $path,
                'thumbnail_path' => $path,
            ]);
            if (! $photo->save()) {
                throw new RuntimeException('The photo record could not be saved.');
            }

            return $photo->toArray();
        });
    }
}
