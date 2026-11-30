<?php

use App\Services\Audit;
use App\Support\Districts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rewrites free-text districts ("mymensingh", "Jessore", "ময়মনসিংহ") to the canonical
 * name, so officers see every field in their district. Values that match nothing
 * are left alone for an admin to fix. The audit trail itself is never rewritten.
 */
return new class extends Migration
{
    private const TABLES = ['users', 'fields', 'listings', 'buy_posts'];

    public function up(): void
    {
        $audit = app(Audit::class);
        foreach (self::TABLES as $table) {
            $values = DB::table($table)->whereNotNull('district')->distinct()->pluck('district');
            foreach ($values as $value) {
                $canonical = Districts::normalize($value);
                if ($canonical === null || $canonical === $value) {
                    continue;
                }
                $rows = DB::table($table)->where('district', $value)->update(['district' => $canonical]);
                $audit->record('district.normalized', changes: ['before' => ['district' => $value], 'after' => ['district' => $canonical, 'table' => $table, 'rows' => $rows]], context: ['actor' => null, 'label' => $table, 'district' => $canonical]);
            }
        }
    }

    public function down(): void
    {
        // The original spellings are kept in the audit trail; there is nothing safe to undo here.
    }
};
