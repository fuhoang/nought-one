<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\ReplaceRetentionSelectionsRequest;
use App\Services\CardAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RetentionSelectionController
{
    public function show(Request $request, CardAvailability $availability): JsonResponse
    {
        $data = $availability->retentionSelections($request->user(), CarbonImmutable::now('UTC'));

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function update(ReplaceRetentionSelectionsRequest $request, CardAvailability $availability): JsonResponse
    {
        $data = $availability->replaceRetentionSelections(
            $request->user(),
            $request->slots('expected_selections'),
            $request->slots('selections'),
        );

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
