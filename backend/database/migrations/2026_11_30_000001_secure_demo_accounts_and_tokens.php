<?php

use App\Services\Audit;
use App\Support\DemoAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demo accounts get a flag and lose their well-known password, and tokens issued
 * before expiry existed get one, so a leaked old token stops working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('is_demo')->default(false)->index();
        });

        $audit = app(Audit::class);
        DemoAccounts::secure($audit);

        $days = (int) config('sanctum.token_ttl_days', 30);
        $tokens = DB::table('personal_access_tokens')->whereNull('expires_at')->update(['expires_at' => now()->addDays($days)]);
        if ($tokens > 0) {
            $audit->record('auth.tokens_expiry_set', changes: ['after' => ['tokens' => $tokens, 'days' => $days]], context: ['actor' => null]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropIndex(['is_demo']);
            $t->dropColumn('is_demo');
        });
    }
};
