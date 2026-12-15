<?php

namespace App\Providers;

use App\Models\Field;
use App\Models\Offer;
use App\Models\Scan;
use App\Services\Prices\PriceInsights;
use App\Services\Sms\HttpSmsSender;
use App\Services\Sms\LogSmsSender;
use App\Services\Sms\SmsNotifier;
use App\Services\Sms\SmsSender;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

/**
 * WS4 wiring: the SMS driver, SMS notifications on model events (so no controller has to change),
 * and live DAM prices in place of the fixed reference prices in config('agri.crops.*.price').
 */
class ReachServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SmsSender::class, fn () => config('services.sms.driver') === 'http' ? new HttpSmsSender : new LogSmsSender);
    }

    public function boot(): void
    {
        $this->useLivePrices();

        // Officer verdict on a scan → tell the farmer.
        Scan::updated(function (Scan $scan) {
            if ($scan->wasChanged('verdict') && $scan->verdict) {
                $field = $scan->field()->with('farmer')->first();
                app(SmsNotifier::class)->notify($field?->farmer, 'scan_verdict', [
                    'field' => $field?->name,
                    'verdict' => trans("sms.verdicts.{$scan->verdict}", [], 'bn'),
                ]);
            }
        });

        // Weather risk turns severe → warn the farmer once (only on the change, not every hour).
        Field::updated(function (Field $field) {
            if ($field->wasChanged('weather_risk') && $field->weather_risk === 'high') {
                // Explicit load: the hourly sync saves fields in a loop, and only this branch needs the farmer.
                app(SmsNotifier::class)->notify($field->loadMissing('farmer')->farmer, 'weather_high', ['field' => $field->name]);
            }
        });

        // Offer accepted → tell the other side. Offer countered → tell whoever must answer now.
        Offer::updated(function (Offer $offer) {
            $notifies = ($offer->wasChanged('status') && $offer->status === 'accepted')
                || ($offer->status === 'pending' && $offer->wasChanged('turn_user_id'));
            if (! $notifies) {
                return; // closing a listing rejects offers in a loop; those send nothing and load nothing
            }
            $offer->loadMissing('farmer', 'buyer', 'listing', 'buyPost');
            $params = fn () => [
                'crop' => config('agri.crops.'.($offer->listing?->crop ?? $offer->buyPost?->crop).'.bn', ''),
                'qty' => rtrim(rtrim(number_format($offer->quantity_kg, 2, '.', ''), '0'), '.'),
                'price' => rtrim(rtrim(number_format($offer->price_per_kg, 2, '.', ''), '0'), '.'),
            ];
            if ($offer->wasChanged('status') && $offer->status === 'accepted') {
                $otherId = Auth::id() === $offer->farmer_id ? $offer->buyer_id : $offer->farmer_id;
                app(SmsNotifier::class)->notify($otherId === $offer->farmer_id ? $offer->farmer : $offer->buyer, 'offer_accepted', $params());
            } elseif ($offer->status === 'pending' && $offer->wasChanged('turn_user_id')) {
                $next = $offer->turn_user_id === $offer->farmer_id ? $offer->farmer : $offer->buyer;
                app(SmsNotifier::class)->notify($next, 'offer_countered', $params());
            }
        });
    }

    /**
     * Every place that reads config('agri.crops.X.price') (market reference price, catalog,
     * YieldMax expected value) now gets the latest DAM wholesale price when there is one.
     * One cached lookup per request; any failure leaves the config prices as they are.
     */
    private function useLivePrices(): void
    {
        if (! config('agri.prices.override_reference', true)) {
            return;
        }
        $this->app->booted(function () {
            foreach (app(PriceInsights::class)->referencePrices() as $crop => $price) {
                if (config("agri.crops.$crop") && $price > 0) {
                    config(["agri.crops.$crop.price" => $price]);
                }
            }
        });
    }
}
