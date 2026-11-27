<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\MovementProposal;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MovementController extends Controller
{
    public function show(Request $request, int $plantId, MovementProposal $proposal): JsonResponse
    {
        $user = new UserId((int) $request->user()?->getAuthIdentifier());

        return response()->json($proposal->today($user, $plantId))->header('Cache-Control', 'private, no-store');
    }
}
