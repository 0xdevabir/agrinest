<?php

namespace App\Support;

use App\Models\User;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The seeded demo world's accounts. They never have a known password. */
class DemoAccounts
{
    /** Phone numbers the demo seeder has ever used. */
    public static function phones(): array
    {
        $phones = array_map(fn ($n) => sprintf('0170000000%d', $n), range(1, 7));
        foreach (range(10, 23) as $n) {
            $phones[] = '017000000'.$n;
        }

        return $phones;
    }

    /**
     * Marks the seeded accounts as demo and gives each a fresh random password,
     * so a password like "password" from an older seed stops working.
     *
     * @return int accounts secured
     */
    public static function secure(?Audit $audit = null): int
    {
        $users = User::query()->whereIn('phone', self::phones())->orWhere('is_demo', true)->get();
        foreach ($users as $user) {
            DB::table('users')->where('id', $user->id)->update([
                'is_demo' => true,
                'password' => bcrypt(Str::random(48)),
            ]);
            $audit?->record('user.demo_secured', $user, context: ['actor' => null]);
        }

        return $users->count();
    }
}
