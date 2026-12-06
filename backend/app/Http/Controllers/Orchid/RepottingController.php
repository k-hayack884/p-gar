<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\RepottingProposal;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Repositories\OrchidRepottingLogs;
use App\Support\JapanTime;
use App\Support\WorkDateRange;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

final class RepottingController extends Controller
{
    public function show(Request $request, int $plantId, RepottingProposal $proposal): JsonResponse
    {
        $user = new UserId((int) $request->user()?->getAuthIdentifier());

        return response()->json($proposal->today($user, $plantId))->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request, int $plantId, OrchidRepottingLogs $logs): JsonResponse
    {
        $user = $this->owner($request, $plantId);

        return response()->json($logs->forPlant($user, $plantId)->latest('worked_at')->latest('id')->paginate());
    }

    public function store(Request $request, int $plantId, OrchidRepottingLogs $logs): JsonResponse
    {
        $user = $this->owner($request, $plantId);
        $attributes = $request->validate([
            'worked_at' => ['required', 'date'],
            'memo' => ['nullable', 'string', 'max:500'],
            'client_uuid' => ['nullable', 'uuid'],
        ]);
        $inputWorkedAt = $attributes['worked_at'];
        $attributes['worked_at'] = Carbon::parse($inputWorkedAt, JapanTime::TIMEZONE)
            ->setTimezone(JapanTime::TIMEZONE)->toDateTimeString();

        $uuid = $attributes['client_uuid'] ?? null;
        if ($uuid === null || ! WorkLog::query()->where('client_uuid', $uuid)->exists()) {
            WorkDateRange::validate($inputWorkedAt, 'worked_at');
        }

        try {
            $record = $logs->record($user, $plantId, $attributes);
        } catch (UniqueConstraintViolationException $exception) {
            $uuid = $attributes['client_uuid'] ?? null;
            if ($uuid === null) {
                throw $exception;
            }
            $record = $logs->forPlant($user, $plantId)->where('client_uuid', $uuid)->first();
            abort_if($record === null, 409);

            return response()->json($record);
        }

        return response()->json($record, 201);
    }

    private function owner(Request $request, int $plantId): UserId
    {
        $user = new UserId((int) $request->user()?->getAuthIdentifier());
        Plant::orchidQuery()->where('user_id', $user->value)->findOrFail($plantId);

        return $user;
    }
}
