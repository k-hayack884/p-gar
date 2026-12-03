<?php

namespace App\Http\Controllers\Orchid;

use App\Application\UseCases\Orchid\CareProposals;
use App\Domain\ValueObjects\UserId;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CareProposalController extends Controller
{
    public function __invoke(Request $request, CareProposals $proposals): JsonResponse
    {
        $user = new UserId((int) $request->user()?->getAuthIdentifier());

        return response()->json($proposals->today($user))->header('Cache-Control', 'private, no-store');
    }
}
