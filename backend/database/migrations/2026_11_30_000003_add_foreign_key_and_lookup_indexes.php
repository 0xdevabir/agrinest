<?php

use App\Models\Offer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Postgres does not index foreign keys by itself. These cover every join and
 * filter the dashboards, queues and market run, plus partial unique indexes
 * that make "one open bid per buyer per listing" a database guarantee.
 */
return new class extends Migration
{
    private const INDEXES = [
        'users' => [['agent_id']],
        'fields' => [['farmer_id'], ['created_by']],
        'crop_cycles' => [['field_id', 'status']],
        'scans' => [['field_id', 'created_at'], ['submitted_by', 'created_at'], ['reviewed_by', 'reviewed_at'], ['crop_cycle_id']],
        'scan_photos' => [['scan_id']],
        'guidance' => [['field_id', 'done_at'], ['officer_id', 'created_at'], ['scan_id']],
        'listings' => [['farmer_id', 'status'], ['field_id']],
        'buy_posts' => [['buyer_id', 'status']],
        'offers' => [['listing_id', 'status'], ['buy_post_id', 'status'], ['buyer_id', 'updated_at'], ['farmer_id', 'updated_at'], ['turn_user_id']],
        'offer_rounds' => [['offer_id'], ['user_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $t) use ($indexes) {
                foreach ($indexes as $columns) {
                    $t->index($columns);
                }
            });
        }

        $this->closeDuplicatePendingOffers();
        DB::statement("CREATE UNIQUE INDEX offers_one_pending_bid ON offers (listing_id, buyer_id) WHERE status = 'pending' AND listing_id IS NOT NULL");
        DB::statement("CREATE UNIQUE INDEX offers_one_pending_sale ON offers (buy_post_id, farmer_id) WHERE status = 'pending' AND buy_post_id IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS offers_one_pending_bid');
        DB::statement('DROP INDEX IF EXISTS offers_one_pending_sale');
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $t) use ($indexes) {
                foreach ($indexes as $columns) {
                    $t->dropIndex($columns);
                }
            });
        }
    }

    /** Older racing requests may have left two pending offers for one pair; keep the newest. Each rejection is audited by the model. */
    private function closeDuplicatePendingOffers(): void
    {
        foreach ([['listing_id', 'buyer_id'], ['buy_post_id', 'farmer_id']] as [$target, $party]) {
            $keep = DB::table('offers')->where('status', 'pending')->whereNotNull($target)
                ->selectRaw("MAX(id) as id, $target, $party")->groupBy($target, $party)->havingRaw('COUNT(*) > 1')->get();
            foreach ($keep as $row) {
                Offer::where('status', 'pending')->where($target, $row->$target)->where($party, $row->$party)
                    ->where('id', '<', $row->id)->get()
                    ->each(fn (Offer $offer) => $offer->update(['status' => 'rejected']));
            }
        }
    }
};
