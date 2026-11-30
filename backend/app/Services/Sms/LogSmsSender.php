<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/** The default driver: writes the message to the log instead of sending it (dev, demo, CI). */
class LogSmsSender implements SmsSender
{
    public function name(): string
    {
        return 'log';
    }

    public function send(string $to, string $message): array
    {
        Log::info('sms.log', ['to' => SmsNotifier::mask($to), 'message' => $message]);

        return ['ok' => true, 'response' => 'logged', 'message_id' => null];
    }
}
