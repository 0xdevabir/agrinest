<?php

namespace App\Jobs;

use App\Models\DisasterEvent;
use App\Models\User;
use App\Services\Sms\SmsNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells every farmer with land in an active event's area to report damage. Goes through SmsNotifier,
 * so SMS consent is checked and each message also lands in the farmer's in-app alerts (GET /api/alerts),
 * consented or not. Runs once per event: notified_at is claimed atomically.
 */
class NotifyDisasterArea implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct(public int $eventId) {}

    public function handle(SmsNotifier $sms): void
    {
        $event = DisasterEvent::find($this->eventId);
        if (! $event || $event->status !== 'active') {
            return;
        }
        $claimed = DisasterEvent::whereKey($event->id)->whereNull('notified_at')->update(['notified_at' => now()]);
        if (! $claimed) {
            return;
        }

        $name = config("disaster.types.{$event->type}.bn", $event->type).' — '.$event->name;
        User::query()
            ->where('role', 'farmer')
            ->whereIn('id', $event->affectedFields()->select('farmer_id'))
            ->chunkById(200, function ($farmers) use ($sms, $name) {
                foreach ($farmers as $farmer) {
                    $sms->notify($farmer, 'disaster_report', ['event' => $name]);
                }
            });
    }
}
