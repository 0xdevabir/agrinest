<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Services\BroadcastAudience;
use App\Services\Sms\SmsNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fans one advisory out to every farmer in the audience, in chunks. Each farmer gets an in-app
 * alert; SmsNotifier also texts the ones who agreed to SMS. Safe to retry: farmers who already
 * have this broadcast in their alerts are skipped.
 */
class SendBroadcast implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(public int $broadcastId) {}

    public function handle(BroadcastAudience $audience, SmsNotifier $sms): void
    {
        $broadcast = Broadcast::with('officer')->find($this->broadcastId);
        if (! $broadcast || $broadcast->status === 'sent' || ! $broadcast->officer) {
            return;
        }
        $template = 'broadcast_'.$broadcast->id;
        $audience->farmers($broadcast->officer, $broadcast->audience['filters'] ?? [])
            ->whereDoesntHave('smsLogs', fn ($q) => $q->where('template', $template))
            ->select('id', 'phone')->chunkById(200, function ($farmers) use ($broadcast, $sms) {
                foreach ($farmers as $farmer) {
                    $sms->notify($farmer, 'broadcast', ['body' => $broadcast->body, 'officer' => $broadcast->officer->name], 'broadcast_'.$broadcast->id);
                }
                $broadcast->increment('queued', $farmers->count());
            });
        $broadcast->update(['status' => 'sent']);
    }
}
