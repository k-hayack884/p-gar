<?php

namespace App\Application\UseCases\Orchid;

use App\Application\Services\MorphTargetResolver;
use App\Domain\ValueObjects\ImageableType;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Repositories\PhotoEloquentRepository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final readonly class RecordPhotoUseCase
{
    public function __construct(private MorphTargetResolver $targets, private PhotoEloquentRepository $photos) {}

    public function execute(UserId $userId, int $plantId, string $type, string $subject, string $takenOn, UploadedFile $image): array
    {
        $target = $this->targets->resolve($userId, $type, $plantId, [ImageableType::Plant->value]);
        $path = $image->store('orchid/photos', 'local');
        if ($path === false) {
            throw new RuntimeException('The photo file could not be saved.');
        }

        try {
            return $this->photos->create($userId, $target, $subject, $takenOn.' 00:00:00', $path);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
    }
}
