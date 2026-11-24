<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\CreateZoneUseCase;
use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orchid\StoreZoneRequest;
use App\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;

class ZoneController extends Controller
{
    public function __construct(private readonly CreateZoneUseCase $createZone) {}

    public function store(StoreZoneRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();

        try {
            $zone = $this->createZone->execute(
                new UserId((int) $user->getAuthIdentifier()),
                (int) $data['site_id'],
                $data['name'],
                $data['exposure'] ?? null,
                $data['rain_exposure'] ?? null,
                isset($data['shade_percentage']) ? (int) $data['shade_percentage'] : null,
                $data['wind_exposure'] ?? null,
            );
        } catch (NotFoundInScopeException) {
            abort(404);
        }

        return response()->json($zone, 201);
    }
}
