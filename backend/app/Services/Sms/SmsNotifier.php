<?php

namespace App\Services\Sms;

use App\Jobs\SendSms;
use App\Models\Consent;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one way the app texts a user: checks SMS consent, renders a Bangla template (lang/bn/sms.php),
 * logs the message with a masked number, and queues the send. Never throws into the caller, so a
 * notification can never break the action that triggered it (a verdict, an accepted offer…).
 */
class SmsNotifier
{
    /** `$logAs` names the message in the log when one template serves many sends (a broadcast). */
    public function notify(?User $user, string $template, array $params = [], ?string $logAs = null): ?SmsLog
    {
        try {
            if (! $user || ! $user->phone) {
                return null;
            }
            $body = trans("sms.$template", $params, 'bn');
            $size = SmsSegments::count($body);
            $consented = Consent::active($user->id, 'sms');

            $log = SmsLog::create([
                'user_id' => $user->id,
                'phone_masked' => self::mask($user->phone),
                'template' => $logAs ?? $template,
                'body' => $body,
                'status' => $consented ? 'queued' : 'skipped_no_consent',
                'driver' => config('services.sms.driver'),
                'segments' => $size['segments'],
                'unicode' => $size['unicode'],
            ]);
            app(Audit::class)->record('sms.'.$log->status, $user, ['template' => $template, 'sms_log_id' => $log->id, 'segments' => $size['segments']], ['actor' => null]);

            if ($consented) {
                SendSms::dispatch($log->id)->afterCommit();
            }

            return $log;
        } catch (Throwable $e) {
            Log::error('sms.notify failed', ['template' => $template, 'user' => $user?->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** 01712345678 → 017****5678. The full number is never stored in the SMS log. */
    public static function mask(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return strlen($digits) <= 7 ? str_repeat('*', strlen($digits)) : substr($digits, 0, 3).str_repeat('*', strlen($digits) - 7).substr($digits, -4);
    }

    /** Bangladeshi numbers in the 8801XXXXXXXXX form gateways expect; null if not a BD mobile. */
    public static function normalise(string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', $phone);
        $digits = preg_replace('/^(?:00)?880/', '', $digits);
        $digits = ltrim($digits, '0');

        return preg_match('/^1[3-9]\d{8}$/', $digits) ? '880'.$digits : null;
    }
}
