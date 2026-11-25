<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\AnalyzePhotoUseCase;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orchid\CorrectPhotoAnalysisRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PhotoAnalysisController extends Controller
{
    public function __construct(private readonly AnalyzePhotoUseCase $photos) {}

    public function show(Request $request, int $plantId, int $photoId): JsonResponse
    {
        return response()->json($this->photos->latest(
            new UserId((int) $request->user()?->getAuthIdentifier()),
            $plantId,
            $photoId,
        ));
    }

    public function store(Request $request, int $plantId, int $photoId): JsonResponse
    {
        $analysis = $this->photos->analyze(new UserId((int) $request->user()?->getAuthIdentifier()), $plantId, $photoId);
        $status = match ($analysis->getAttribute('failure_reason')) {
            null => 201,
            'not_configured' => 503,
            'image_unavailable' => 422,
            default => 502,
        };

        return response()->json($analysis, $status);
    }

    public function update(CorrectPhotoAnalysisRequest $request, int $plantId, int $photoId, int $analysisId): JsonResponse
    {
        $analysis = $this->photos->correct(
            new UserId((int) $request->user()?->getAuthIdentifier()),
            $plantId,
            $photoId,
            $analysisId,
            $request->validated(),
        );

        return response()->json($analysis);
    }
}
