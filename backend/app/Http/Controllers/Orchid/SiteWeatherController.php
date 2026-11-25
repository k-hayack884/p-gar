<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\SiteWeather;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SiteWeatherController extends Controller
{
    public function __construct(private readonly SiteWeather $weather) {}

    public function updateCoordinates(Request $request, int $siteId): JsonResponse
    {
        $coordinates = $request->validate([
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
        ]);

        return response()->json($this->weather->updateCoordinates(
            new UserId((int) $request->user()?->getAuthIdentifier()),
            $siteId,
            $coordinates,
        ));
    }

    public function show(Request $request, int $siteId): JsonResponse
    {
        return response()->json($this->weather->latest(
            new UserId((int) $request->user()?->getAuthIdentifier()),
            $siteId,
        ));
    }
}
