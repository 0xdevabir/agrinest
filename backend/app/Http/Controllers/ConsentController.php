<?php

namespace App\Http\Controllers;

use App\Models\Consent;
use App\Models\DataDeletionRequest;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Consent under Bangladesh's Personal Data Protection Ordinance 2025: specific per purpose,
 * versioned, withdrawable at any time, and every change is in the audit trail.
 */
class ConsentController extends Controller
{
    private const PURPOSES = [
        'sms' => ['bn' => 'ফসল, আবহাওয়া ও বাজারের খবর SMS-এ পাঠানো', 'en' => 'Send crop, weather and market alerts by SMS'],
        'location' => ['bn' => 'জমির অবস্থান দিয়ে আবহাওয়া ও মানচিত্র দেখানো', 'en' => 'Use your field location for weather and maps'],
        'photo_training' => ['bn' => 'আপনার ফসলের ছবি (নাম ছাড়া) রোগ শনাক্তকরণ মডেল উন্নত করতে ব্যবহার', 'en' => 'Use your crop photos (without your name) to improve the disease model'],
    ];

    /** GET /api/consents: the current state of each purpose, with its text and version. */
    public function index(Request $request): JsonResponse
    {
        $rows = Consent::where('user_id', $request->user()->id)->latest('id')->get()->groupBy('purpose');

        return response()->json([
            'version' => config('agri.consent.version'),
            'consents' => collect(config('agri.consent.purposes'))->map(function (string $purpose) use ($rows) {
                $latest = $rows->get($purpose)?->first();

                return [
                    'purpose' => $purpose,
                    'label' => self::PURPOSES[$purpose] ?? ['bn' => $purpose, 'en' => $purpose],
                    'granted' => (bool) ($latest && $latest->granted_at && ! $latest->withdrawn_at),
                    'version' => $latest?->version,
                    'granted_at' => $latest?->granted_at?->toIso8601String(),
                    'withdrawn_at' => $latest?->withdrawn_at?->toIso8601String(),
                ];
            })->values(),
        ]);
    }

    /** POST /api/consents {purpose, granted: bool} */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purpose' => ['required', Rule::in(config('agri.consent.purposes'))],
            'granted' => ['required', 'boolean'],
        ], ['purpose.in' => __('reach.consent_unknown_purpose', [], 'bn')]);
        $user = $request->user();

        DB::transaction(function () use ($data, $user, $request) {
            $active = Consent::where('user_id', $user->id)->where('purpose', $data['purpose'])
                ->whereNull('withdrawn_at')->lockForUpdate()->get();
            if ($data['granted']) {
                if ($active->isEmpty() || $active->first()->version !== config('agri.consent.version')) {
                    $active->each->update(['withdrawn_at' => now()]);
                    Consent::create([
                        'user_id' => $user->id,
                        'purpose' => $data['purpose'],
                        'version' => config('agri.consent.version'),
                        'granted_at' => now(),
                        'ip' => $request->ip(),
                        'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                    ]);
                }
            } else {
                $active->each->update(['withdrawn_at' => now()]);
            }
        });

        return response()->json([
            'ok' => true,
            'message' => __($data['granted'] ? 'reach.consent_granted' : 'reach.consent_withdrawn', [], 'bn'),
            'message_en' => __($data['granted'] ? 'reach.consent_granted' : 'reach.consent_withdrawn', [], 'en'),
        ] + $this->index($request)->getData(true));
    }

    /**
     * POST /api/me/delete-request {confirm: true, reason?}
     * Farmers and buyers are anonymised at once (name, phone, tokens, consents); their field and
     * market records stay, unlinked from a person, because other people's deals and the audit chain
     * depend on them. Officers, agents and admins act for the state, so their request waits for review.
     */
    public function deleteRequest(Request $request): JsonResponse
    {
        $request->validate(['confirm' => ['accepted'], 'reason' => ['nullable', 'string', 'max:500']],
            ['confirm.accepted' => __('reach.delete_confirm', [], 'bn')]);
        $user = $request->user();
        $simple = $user->isRole('farmer', 'buyer');

        $deletion = DB::transaction(function () use ($user, $request, $simple) {
            $deletion = DataDeletionRequest::create([
                'user_id' => $user->id,
                'status' => $simple ? 'anonymised' : 'pending_review',
                'reason' => $request->input('reason'),
                'ip' => $request->ip(),
                'anonymised_at' => $simple ? now() : null,
            ]);
            if ($simple) {
                Consent::where('user_id', $user->id)->whereNull('withdrawn_at')->get()->each->update(['withdrawn_at' => now()]);
                // saveQuietly: the generic model audit would copy the old name and phone into the
                // append-only trail; the explicit entry below records the event without them.
                $user->forceFill(['name' => 'Deleted user', 'phone' => 'deleted-'.$user->id, 'village' => null, 'password' => Str::random(64)])->saveQuietly();
                app(Audit::class)->record('user.anonymised', $user, ['deletion_request_id' => $deletion->id]);
                $user->tokens()->delete();
            }

            return $deletion;
        });

        $key = $simple ? 'reach.delete_received' : 'reach.delete_pending';

        return response()->json([
            'ok' => true,
            'status' => $deletion->status,
            'message' => __($key, [], 'bn'),
            'message_en' => __($key, [], 'en'),
        ], 202);
    }
}
