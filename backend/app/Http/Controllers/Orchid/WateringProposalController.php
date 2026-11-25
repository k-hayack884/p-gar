<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\WateringProposal;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WateringProposalController extends Controller
{
    public function show(Request $request, int $plantId, WateringProposal $proposals): JsonResponse
    {
        return response()->json($proposals->today(new UserId((int) $request->user()?->getAuthIdentifier()), $plantId))
            ->header('Cache-Control', 'private, no-store');
    }
}
