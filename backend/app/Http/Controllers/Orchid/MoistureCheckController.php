<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\RecordMoistureCheck;
use App\Domain\Exceptions\NotFoundInScopeException;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MoistureCheckController extends Controller
{
    public function store(Request $request, int $plantId, RecordMoistureCheck $checks): JsonResponse
    {
        $attributes = $request->validate(['client_uuid' => ['required', 'uuid']]);
        $owner = new UserId((int) $request->user()?->getAuthIdentifier());
        try {
            $result = $checks->execute($owner, $plantId, $attributes['client_uuid']);
        } catch (NotFoundInScopeException) {
            abort(404);
        }
        abort_if($result['record'] === null, 409);

        return response()->json(
            $result['record']->only(['id', 'plant_id', 'observed_at', 'pot_dryness', 'client_uuid']),
            $result['created'] ? 201 : 200,
        );
    }
}
