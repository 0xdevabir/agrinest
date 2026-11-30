<?php

namespace App\Http\Controllers;

use App\Models\Field;
use App\Services\NdviClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NdviController extends Controller
{
    /** GET /api/fields/{field}/ndvi: Sentinel-2 crop vigour for a field the user can see. */
    public function show(Request $request, Field $field, NdviClient $ndvi): JsonResponse
    {
        abort_unless($field->isVisibleTo($request->user()), 403);
        $result = $ndvi->forField($field);

        if (! $result['configured']) {
            $result += ['message' => __('reach.ndvi_not_configured', [], 'bn'), 'message_en' => __('reach.ndvi_not_configured', [], 'en')];
        } elseif (! $result['observations']) {
            $result += ['message' => __('reach.ndvi_unavailable', [], 'bn'), 'message_en' => __('reach.ndvi_unavailable', [], 'en')];
        }

        return response()->json(['ndvi' => $result]);
    }
}
