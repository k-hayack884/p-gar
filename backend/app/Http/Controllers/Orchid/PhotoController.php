<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\RecordPhotoUseCase;
use App\Domain\Exceptions\InvalidMorphTypeException;
use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Orchid\StorePhotoRequest;
use App\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class PhotoController extends Controller
{
    public function __construct(private readonly RecordPhotoUseCase $record) {}

    public function store(StorePhotoRequest $request, int $plantId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();

        try {
            $record = $this->record->execute(
                new UserId((int) $user->getAuthIdentifier()),
                $plantId,
                $data['imageable_type'],
                $data['subject'],
                $data['taken_at'],
                $data['image'],
            );
        } catch (InvalidMorphTypeException) {
            throw ValidationException::withMessages(['imageable_type' => 'The selected photo target is invalid.']);
        } catch (NotFoundInScopeException) {
            abort(404);
        }

        return response()->json($record, 201);
    }
}
