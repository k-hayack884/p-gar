<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\RecordMoveUseCase;
use App\Domain\Exceptions\DuplicateMoveException;
use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orchid\StoreMoveRequest;
use App\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;

class MoveController extends Controller
{
    public function __construct(private readonly RecordMoveUseCase $record) {}

    public function store(StoreMoveRequest $request, int $plantId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $record = $this->record->execute(new UserId((int) $user->getAuthIdentifier()), $plantId, $request->validated());
        } catch (DuplicateMoveException) {
            abort(409, 'This move has already been recorded.');
        } catch (NotFoundInScopeException) {
            abort(404);
        }

        return response()->json($record, 201);
    }
}
