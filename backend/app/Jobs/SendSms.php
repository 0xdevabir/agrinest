<?php

namespace App\Jobs;

use App\Models\Consent;
use App\Models\SmsLog;
use App\Services\Sms\SmsNotifier;
use App\Services\Sms\SmsSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one logged SMS. Reads the user's live number at send time (the log keeps only a masked one)
 * and re-checks consent, since it may have been withdrawn while the message was queued.
 * Transient gateway failures are retried with backoff; the final failure is recorded.
 */
class SendSms implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 30;

    public function __construct(public int $smsLogId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(SmsSender $sender): void
    {
        $log = SmsLog::with('user:id,phone')->find($this->smsLogId);
        if (! $log || $log->status !== 'queued') {
            return;
        }
        $log->increment('attempts');

        if (! $log->user || ! Consent::active($log->user_id, 'sms')) {
            $log->update(['status' => 'skipped_no_consent']);

            return;
        }
        $to = SmsNotifier::normalise((string) $log->user->phone);
        if (! $to) {
            $log->update(['status' => 'failed', 'provider_response' => 'Not a Bangladeshi mobile number']);

            return;
        }

        try {
            $result = $sender->send($to, $log->body);
        } catch (Throwable $e) {
            // A real queue retries with backoff. On the sync queue (compose runs QUEUE_CONNECTION=sync)
            // a throw would reach the user's request, so record the failure instead.
            if ($this->job && $this->job->getConnectionName() !== 'sync' && $this->attempts() < $this->tries) {
                throw $e;
            }
            $result = ['ok' => false, 'response' => mb_substr($e->getMessage(), 0, 1000), 'message_id' => null];
        }
        $log->update([
            'status' => $result['ok'] ? 'sent' : 'failed',
            'driver' => $sender->name(),
            'provider_response' => $result['response'],
            'provider_message_id' => $result['message_id'],
            'sent_at' => $result['ok'] ? now() : null,
        ]);
    }

    public function failed(?Throwable $e): void
    {
        SmsLog::whereKey($this->smsLogId)->where('status', 'queued')
            ->update(['status' => 'failed', 'provider_response' => mb_substr((string) $e?->getMessage(), 0, 1000)]);
    }
}
