<?php

namespace App\Application\UseCases\Orchid;

use App\Application\Services\Orchid\PhotoAnalysisClient;
use App\Domain\ValueObjects\ImageableType;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\OrchidPhotoAnalysis;
use App\Infrastructure\Models\Photo;
use App\Infrastructure\Models\Plant;

final readonly class AnalyzePhotoUseCase
{
    public function __construct(private PhotoAnalysisClient $client) {}

    public function analyze(UserId $userId, int $plantId, int $photoId): OrchidPhotoAnalysis
    {
        $photo = $this->ownedPhoto($userId, $plantId, $photoId);
        $outcome = $this->client->analyze((string) $photo->getAttribute('path'));

        return OrchidPhotoAnalysis::query()->create(['photo_id' => $photo->getKey(), ...$outcome]);
    }

    /** @param array<string, mixed> $correction */
    public function correct(UserId $userId, int $plantId, int $photoId, int $analysisId, array $correction): OrchidPhotoAnalysis
    {
        $photo = $this->ownedPhoto($userId, $plantId, $photoId);
        $query = OrchidPhotoAnalysis::query()->where('photo_id', $photo->getKey());
        $query->whereNull('failure_reason');
        $analysis = $query->findOrFail($analysisId);
        $analysis->update(['correction' => $correction]);

        return $analysis;
    }

    private function ownedPhoto(UserId $userId, int $plantId, int $photoId): Photo
    {
        Plant::orchidQuery()->where('user_id', $userId->value)->findOrFail($plantId);

        return Photo::query()
            ->where('user_id', $userId->value)
            ->where('imageable_type', ImageableType::Plant->value)
            ->where('imageable_id', $plantId)
            ->findOrFail($photoId);
    }
}
