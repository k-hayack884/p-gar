<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\ManageOrchidPlantsUseCase;
use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orchid\IdentifyPlantRequest;
use App\Http\Requests\Orchid\SearchPlantsRequest;
use App\Http\Requests\Orchid\StorePlantRequest;
use App\Infrastructure\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;

class PlantController extends Controller
{
    public function __construct(private readonly ManageOrchidPlantsUseCase $plants) {}

    public function store(StorePlantRequest $request): JsonResponse
    {
        $data = $request->validated();
        $zoneId = (int) $data['zone_id'];
        unset($data['zone_id']);

        try {
            $plant = $this->plants->create($this->userId($request), $zoneId, $data);
        } catch (NotFoundInScopeException) {
            abort(404);
        }

        return response()->json($plant, 201);
    }

    public function identify(IdentifyPlantRequest $request, int $plantId): JsonResponse
    {
        try {
            $plant = $this->plants->identify($this->userId($request), $plantId, $request->validated());
        } catch (NotFoundInScopeException) {
            abort(404);
        }

        return response()->json($plant);
    }

    public function search(SearchPlantsRequest $request): JsonResponse
    {
        return response()->json($this->plants->search($this->userId($request), $request->string('q')->toString()));
    }

    private function userId(FormRequest $request): UserId
    {
        /** @var User $user */
        $user = $request->user();

        return new UserId((int) $user->getAuthIdentifier());
    }
}
