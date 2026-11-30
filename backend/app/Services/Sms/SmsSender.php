<?php

namespace App\Services\Sms;

interface SmsSender
{
    /**
     * Send one message. Never throws for a provider-side rejection; throws only for a transient
     * failure (timeout, 5xx) so the queued job can retry with backoff.
     *
     * @param  string  $to  Bangladeshi number in 8801XXXXXXXXX form
     * @return array{ok: bool, response: string|null, message_id: string|null}
     */
    public function send(string $to, string $message): array;

    public function name(): string;
}
