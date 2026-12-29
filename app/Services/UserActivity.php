<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** "Active" means signed in, registered, or created a post. Background polling does not count. */
class UserActivity
{
    public static function record(User $user, bool $signedIn = false): void
    {
        // Never let bookkeeping break a sign-in or a post.
        try {
            $columns = ['last_active_at' => now()] + ($signedIn ? ['last_login_at' => now()] : []);
            DB::table('users')->where('id', $user->getKey())->update($columns);
            DB::table('user_activity_days')->insertOrIgnore(['user_id' => $user->getKey(), 'date' => now()->toDateString()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
