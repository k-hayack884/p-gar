<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\RecordWatering;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Infrastructure\Models\Plant;
use App\Support\JapanTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

final class WateringRecordController extends Controller
{
    public function store(Request $request, int $plantId, RecordWatering $waterings): JsonResponse
    {
        $user = new UserId((int) $request->user()?->getAuthIdentifier());
        Plant::orchidQuery()->where('user_id', $user->value)->findOrFail($plantId);
        $attributes = $request->validate([
            'worked_at' => ['required', 'date', 'regex:/^\d{4}-\d{2}-\d{2}[Tt ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:[Zz]|[+-]\d{2}:\d{2})$/'],
            'client_uuid' => ['required', 'uuid'],
        ]);
        $workedAt = Carbon::parse($attributes['worked_at'])->setTimezone(JapanTime::TIMEZONE)->toDateTimeString();
        $result = $waterings->execute($user, $plantId, $workedAt, $attributes['client_uuid']);
        abort_if($result['record'] === null, 409);

        return response()->json($result['record'], $result['created'] ? 201 : 200);
    }
}
