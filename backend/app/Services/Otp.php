<?php

namespace App\Services;

use App\Models\OtpCode;
use App\Models\SmsLog;
use App\Models\User;
use App\Services\Sms\SmsNotifier;
use App\Services\Sms\SmsSegments;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Six-digit SMS codes for sign-in and password reset. A code lasts five minutes and allows five
 * guesses; asking again replaces it. The code is sent at once, not queued (the farmer is waiting),
 * and it is never stored or logged in clear: the SMS log keeps the message with the digits masked.
 * OTP messages are transactional, so they are sent without the marketing-SMS consent.
 */
class Otp
{
    public const TTL_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private SmsSender $sender, private Audit $audit) {}

    /** Sends a code; returns it only so local demos can show it (see AuthController::requestOtp). */
    /** `$template` and `$params` word the SMS for other uses, such as confirming an incentive handover. */
    public function issue(User $user, string $purpose, string $template = 'otp', array $params = []): string
    {
        $code = (string) random_int(100000, 999999);
        DB::transaction(function () use ($user, $purpose, $code) {
            OtpCode::where('user_id', $user->id)->where('purpose', $purpose)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            OtpCode::create(['user_id' => $user->id, 'purpose' => $purpose, 'code_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(self::TTL_MINUTES)]);
        });

        $body = trans("sms.$template", $params + ['code' => $code, 'minutes' => self::TTL_MINUTES], 'bn');
        $size = SmsSegments::count($body);
        $log = SmsLog::create([
            'user_id' => $user->id, 'phone_masked' => SmsNotifier::mask($user->phone), 'template' => 'otp_'.$purpose,
            'body' => str_replace($code, '******', $body), 'status' => 'queued', 'driver' => $this->sender->name(),
            'segments' => $size['segments'], 'unicode' => $size['unicode'], 'attempts' => 1,
        ]);
        try {
            $to = SmsNotifier::normalise($user->phone);
            $result = $to ? $this->sender->send($to, $body) : ['ok' => false, 'response' => 'Not a Bangladeshi mobile number', 'message_id' => null];
        } catch (Throwable $e) {
            Log::warning('otp.send failed', ['user' => $user->id, 'error' => $e->getMessage()]);
            $result = ['ok' => false, 'response' => mb_substr($e->getMessage(), 0, 1000), 'message_id' => null];
        }
        $log->update(['status' => $result['ok'] ? 'sent' : 'failed', 'provider_response' => $result['response'],
            'provider_message_id' => $result['message_id'], 'sent_at' => $result['ok'] ? now() : null]);
        $this->audit->record('auth.otp_sent', $user, ['purpose' => $purpose, 'delivered' => $result['ok']], ['actor' => null]);

        return $code;
    }

    /** True once for a right, live code; every wrong guess counts against it. */
    public function check(User $user, string $purpose, string $code): bool
    {
        return DB::transaction(function () use ($user, $purpose, $code) {
            $otp = OtpCode::where('user_id', $user->id)->where('purpose', $purpose)->whereNull('consumed_at')
                ->where('expires_at', '>', now())->latest('id')->lockForUpdate()->first();
            if (! $otp || $otp->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }
            if (! Hash::check($code, $otp->code_hash)) {
                $otp->increment('attempts');

                return false;
            }
            $otp->update(['consumed_at' => now()]);

            return true;
        });
    }
}
