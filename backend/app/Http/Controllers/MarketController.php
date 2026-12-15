<?php

namespace App\Http\Controllers;

use App\Models\BuyPost;
use App\Models\Listing;
use App\Models\Offer;
use App\Models\User;
use App\Services\Game;
use App\Services\ListingCap;
use App\Services\Presenter;
use App\Support\Districts;
use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Listings, buy posts and the offers between them.
 *
 * Concurrency: every state change re-reads its rows under lockForUpdate inside a
 * transaction and re-checks status, turn and quantity there. Locks are always taken
 * in the same order (listing or buy post first, then its offers) so accept and close
 * cannot deadlock. Bulk rejections go through the model one row at a time, so each
 * one is audited.
 */
class MarketController extends Controller
{
    public function __construct(private Presenter $present) {}

    public function board(Request $request): JsonResponse
    {
        $user = $request->user();
        $crop = $request->string('crop')->toString();

        $listings = Listing::where('status', 'open')
            ->when($crop, fn ($q) => $q->where('crop', $crop))
            ->with('farmer:id,name', 'field:id,health_status')->withCount(['offers' => fn ($q) => $q->where('status', 'pending')])
            ->latest()->take(60)->get();
        $posts = BuyPost::where('status', 'open')
            ->when($crop, fn ($q) => $q->where('crop', $crop))
            ->with('buyer:id,name,organization,buyer_type')->withCount(['offers' => fn ($q) => $q->where('status', 'pending')])
            ->latest()->take(60)->get();
        $offers = Offer::where(fn ($q) => $q->where('buyer_id', $user->id)->orWhere('farmer_id', $user->id))
            ->with(Presenter::OFFER_RELATIONS)
            ->latest('updated_at')->take(60)->get();

        return response()->json([
            'listings' => $listings->map(fn ($l) => $this->listing($l, $user->id)),
            'buy_posts' => $posts->map(fn ($p) => $this->buyPost($p, $user->id)),
            'offers' => $offers->map(fn ($o) => $this->present->offer($o, $user->id)),
        ]);
    }

    public function storeListing(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('farmer'), 403, __('agrinest.market.only_farmers_list'));

        $data = $request->validate([
            'crop' => ['required', Rule::in(array_keys(config('agri.crops')))],
            'quantity_kg' => 'required|numeric|min:1|max:100000000',
            'price_per_kg' => 'required|numeric|min:1|max:100000',
            'field_id' => ['nullable', 'integer', Rule::exists('fields', 'id')->where('farmer_id', $user->id)],
            'note' => 'nullable|string|max:500',
        ]);
        // The farmer's row is the lock: two listings sent at once cannot both pass the cap.
        $listing = DB::transaction(function () use ($data, $user) {
            User::whereKey($user->id)->lockForUpdate()->first();
            app(ListingCap::class)->assert($data['field_id'] ?? null, $data['crop'], (float) $data['quantity_kg'], $user->id);

            return Listing::create($data + ['farmer_id' => $user->id, 'district' => $user->district]);
        });

        return response()->json(['listing' => $this->listing($listing->load('farmer', 'field'), $user->id)], 201);
    }

    public function closeListing(Request $request, Listing $listing): JsonResponse
    {
        abort_unless($listing->farmer_id === $request->user()->id, 403);

        DB::transaction(function () use ($listing) {
            $locked = Listing::lockForUpdate()->findOrFail($listing->id);
            abort_unless($locked->status === 'open', 409, __('agrinest.market.listing_closed'));
            $locked->update(['status' => 'closed']);
            $this->rejectPending($locked->offers());
        });

        return response()->json(['ok' => true]);
    }

    public function storeBuyPost(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('buyer'), 403, __('agrinest.market.only_buyers_post'));

        if ($request->filled('district')) {
            $request->merge(['district' => Districts::normalize($request->input('district')) ?? $request->input('district')]);
        }
        $data = $request->validate([
            'crop' => ['required', Rule::in(array_keys(config('agri.crops')))],
            'quantity_kg' => 'required|numeric|min:1|max:100000000',
            'price_per_kg' => 'required|numeric|min:1|max:100000',
            'district' => ['nullable', 'string', Rule::in(Districts::names())],
            'needed_by' => 'nullable|date|after_or_equal:today',
            'note' => 'nullable|string|max:500',
        ], ['district.in' => __('agrinest.district.invalid')]);
        $post = BuyPost::create($data + ['buyer_id' => $user->id, 'district' => $data['district'] ?? $user->district]);

        return response()->json(['buy_post' => $this->buyPost($post->load('buyer'), $user->id)], 201);
    }

    public function closeBuyPost(Request $request, BuyPost $post): JsonResponse
    {
        abort_unless($post->buyer_id === $request->user()->id, 403);

        DB::transaction(function () use ($post) {
            $locked = BuyPost::lockForUpdate()->findOrFail($post->id);
            abort_unless($locked->status === 'open', 409, __('agrinest.market.post_closed'));
            $locked->update(['status' => 'closed']);
            $this->rejectPending($locked->offers());
        });

        return response()->json(['ok' => true]);
    }

    /** A buyer bids on a farmer's listing. */
    public function bid(Request $request, Listing $listing): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('buyer'), 403, __('agrinest.market.only_buyers_bid'));
        abort_unless($listing->status === 'open', 409, __('agrinest.market.listing_closed'));
        $data = $this->validateTerms($request, $listing->quantity_kg);

        return $this->openOffer(
            fn () => Listing::lockForUpdate()->findOrFail($listing->id),
            fn (Listing $l) => $l->offers()->where('buyer_id', $user->id),
            fn (Listing $l) => ['listing_id' => $l->id, 'buyer_id' => $user->id, 'farmer_id' => $l->farmer_id, 'turn_user_id' => $l->farmer_id],
            $data, $user->id, 'listing_closed', 'duplicate_bid',
        );
    }

    /** A farmer offers produce against a buyer's post. */
    public function sellToPost(Request $request, BuyPost $post): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isRole('farmer'), 403, __('agrinest.market.only_farmers_sell'));
        abort_unless($post->status === 'open', 409, __('agrinest.market.post_closed'));
        $data = $this->validateTerms($request, $post->quantity_kg);

        return $this->openOffer(
            function () use ($post, $user, $data) {
                // Same cap as a listing without a field: a farmer cannot promise more than their land grows.
                User::whereKey($user->id)->lockForUpdate()->first();
                app(ListingCap::class)->assert(null, $post->crop, (float) $data['quantity_kg'], $user->id);

                return BuyPost::lockForUpdate()->findOrFail($post->id);
            },
            fn (BuyPost $p) => $p->offers()->where('farmer_id', $user->id),
            fn (BuyPost $p) => ['buy_post_id' => $p->id, 'buyer_id' => $p->buyer_id, 'farmer_id' => $user->id, 'turn_user_id' => $p->buyer_id],
            $data, $user->id, 'post_closed', 'duplicate_offer',
        );
    }

    public function counter(Request $request, Offer $offer): JsonResponse
    {
        $user = $request->user();
        $this->assertTurn($offer, $user->id);
        $limit = $offer->listing?->quantity_kg ?? $offer->buyPost?->quantity_kg;
        $data = $this->validateTerms($request, $limit);

        DB::transaction(function () use ($offer, $user, $data) {
            // Two taps on "counter" must not both pass the turn check.
            $locked = Offer::lockForUpdate()->findOrFail($offer->id);
            $this->assertTurn($locked, $user->id);
            $locked->rounds()->create($data + ['user_id' => $user->id]);
            $locked->update([
                'quantity_kg' => $data['quantity_kg'],
                'price_per_kg' => $data['price_per_kg'],
                'turn_user_id' => $user->id === $locked->buyer_id ? $locked->farmer_id : $locked->buyer_id,
            ]);
        });

        return response()->json(['offer' => $this->present->offer($offer->fresh(), $user->id)]);
    }

    public function accept(Request $request, Offer $offer, Game $game): JsonResponse
    {
        $user = $request->user();
        $this->assertTurn($offer, $user->id);

        DB::transaction(function () use ($offer, $user) {
            // Lock the shared stock first, then the offer, and decide only on what the locked rows say now.
            $target = $offer->listing_id
                ? Listing::lockForUpdate()->findOrFail($offer->listing_id)
                : BuyPost::lockForUpdate()->findOrFail($offer->buy_post_id);
            $locked = Offer::lockForUpdate()->findOrFail($offer->id);
            $this->assertTurn($locked, $user->id);
            abort_unless($target->status === 'open', 409, __('agrinest.market.deal_closed'));
            abort_if($locked->quantity_kg > $target->quantity_kg, 409, __('agrinest.market.not_enough'));

            $remaining = round($target->quantity_kg - $locked->quantity_kg, 2);
            $target->update(['quantity_kg' => max($remaining, 0)] + ($remaining <= 0 ? ['status' => $locked->listing_id ? 'sold' : 'filled'] : []));
            $locked->update(['status' => 'accepted']);

            if ($remaining <= 0) {
                $this->rejectPending($target->offers(), $locked->id);
            }
        });
        $game->award($offer->farmer, 'first_sale', 'first');

        return response()->json(['offer' => $this->present->offer($offer->fresh(), $user->id)]);
    }

    public function reject(Request $request, Offer $offer): JsonResponse
    {
        $user = $request->user();
        abort_unless(in_array($user->id, [$offer->buyer_id, $offer->farmer_id], true), 403);

        DB::transaction(function () use ($offer) {
            $locked = Offer::lockForUpdate()->findOrFail($offer->id);
            abort_unless($locked->status === 'pending', 409, __('agrinest.market.offer_closed'));
            $locked->update(['status' => 'rejected']);
        });

        return response()->json(['offer' => $this->present->offer($offer->fresh(), $user->id)]);
    }

    /**
     * Opens an offer under a lock on its listing or buy post, so the open-status and
     * one-pending-offer-per-party checks cannot race. The partial unique indexes on
     * offers are the last line of defence if they somehow do.
     */
    private function openOffer(Closure $lockTarget, Closure $mine, Closure $parties, array $terms, int $userId, string $closedKey, string $duplicateKey): JsonResponse
    {
        try {
            $offer = DB::transaction(function () use ($lockTarget, $mine, $parties, $terms, $userId, $closedKey, $duplicateKey) {
                $target = $lockTarget();
                abort_unless($target->status === 'open', 409, __("agrinest.market.$closedKey"));
                abort_if($terms['quantity_kg'] > $target->quantity_kg, 409, __('agrinest.market.not_enough'));
                abort_if($mine($target)->where('status', 'pending')->exists(), 409, __("agrinest.market.$duplicateKey"));

                $offer = Offer::create($parties($target) + ['quantity_kg' => $terms['quantity_kg'], 'price_per_kg' => $terms['price_per_kg']]);
                $offer->rounds()->create($terms + ['user_id' => $userId]);

                return $offer;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409, __("agrinest.market.$duplicateKey"));
        }

        return response()->json(['offer' => $this->present->offer($offer, $userId)], 201);
    }

    /** Rejects the pending offers one by one so every rejection lands in the audit trail. */
    private function rejectPending(HasMany $offers, ?int $except = null): void
    {
        $offers->where('status', 'pending')
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->orderBy('id')->lockForUpdate()->get()
            ->each(fn (Offer $o) => $o->update(['status' => 'rejected']));
    }

    private function validateTerms(Request $request, ?float $maxQuantity): array
    {
        return $request->validate([
            'quantity_kg' => 'required|numeric|min:1|max:'.($maxQuantity ?? 100000000),
            'price_per_kg' => 'required|numeric|min:1|max:100000',
            'note' => 'nullable|string|max:500',
        ]);
    }

    private function assertTurn(Offer $offer, int $userId): void
    {
        abort_unless(in_array($userId, [$offer->buyer_id, $offer->farmer_id], true), 403);
        abort_unless($offer->status === 'pending', 409, __('agrinest.market.offer_closed'));
        abort_unless($offer->turn_user_id === $userId, 409, __('agrinest.market.not_your_turn'));
    }

    private function listing(Listing $l, int $viewerId): array
    {
        $crop = config("agri.crops.{$l->crop}");

        return [
            'id' => $l->id,
            'crop' => $l->crop,
            'en' => $crop['en'],
            'bn' => $crop['bn'],
            'emoji' => $crop['emoji'],
            'quantity_kg' => $l->quantity_kg,
            'price_per_kg' => $l->price_per_kg,
            'reference_price' => $crop['price'],
            'district' => $l->district,
            'note' => $l->note,
            'farmer' => $l->farmer->name,
            'mine' => $l->farmer_id === $viewerId,
            'health_status' => $l->field?->health_status,
            'offers_count' => $l->offers_count ?? 0,
            'created_at' => $l->created_at->toIso8601String(),
        ];
    }

    private function buyPost(BuyPost $p, int $viewerId): array
    {
        $crop = config("agri.crops.{$p->crop}");

        return [
            'id' => $p->id,
            'crop' => $p->crop,
            'en' => $crop['en'],
            'bn' => $crop['bn'],
            'emoji' => $crop['emoji'],
            'quantity_kg' => $p->quantity_kg,
            'price_per_kg' => $p->price_per_kg,
            'reference_price' => $crop['price'],
            'district' => $p->district,
            'needed_by' => $p->needed_by?->toDateString(),
            'note' => $p->note,
            'buyer' => $p->buyer->organization ?: $p->buyer->name,
            'buyer_type' => $p->buyer->buyer_type,
            'mine' => $p->buyer_id === $viewerId,
            'offers_count' => $p->offers_count ?? 0,
            'created_at' => $p->created_at->toIso8601String(),
        ];
    }
}
