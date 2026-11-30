<?php

namespace App\Http\Controllers;

use App\Models\Consent;
use App\Models\SmsLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    /**
     * GET /api/alerts: the user's own recent alerts (the same text sent, or that would be sent, by SMS),
     * so a farmer without SMS consent still sees them in the app.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $alerts = SmsLog::where('user_id', $user->id)->latest('id')->limit(50)
            ->get(['id', 'template', 'body', 'status', 'segments', 'created_at', 'sent_at'])
            ->map(fn ($a) => [
                'id' => $a->id,
                'type' => $a->template,
                'text' => $a->body,
                'sms_status' => $a->status,
                'created_at' => $a->created_at->toIso8601String(),
                'sent_at' => $a->sent_at?->toIso8601String(),
            ]);

        return response()->json(['alerts' => $alerts, 'sms_enabled' => Consent::active($user->id, 'sms')]);
    }
}
