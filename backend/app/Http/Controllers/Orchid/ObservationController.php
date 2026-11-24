<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\RecordObservationUseCase;
use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orchid\StoreObservationRequest;
use App\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;

class ObservationController extends Controller
{
    public function __construct(private readonly RecordObservationUseCase $record) {}

    public function store(StoreObservationRequest $request, int $plantId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $record = $this->record->execute(new UserId((int) $user->getAuthIdentifier()), $plantId, $request->validated());
        } catch (NotFoundInScopeException) {
            abort(404);
        }

        return response()->json($record, 201);
    }
}
