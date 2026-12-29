<?php

namespace App\Console\Commands;

use App\Models\SubscriptionAdjustment;
use App\Services\EntitlementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Starts grants whose date has arrived and ends those that have run out. */
class ApplyComplimentaryPlans extends Command
{
    protected $signature = 'entitlements:apply';

    protected $description = 'Start and end complimentary plans';

    public function handle(EntitlementService $entitlements): int
    {
        $due = SubscriptionAdjustment::whereNull('ended_at')->whereNull('revoked_at')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('applied_at')->where('starts_at', '<=', now()))
                ->orWhere('ends_at', '<=', now()))
            ->get();

        foreach ($due as $grant) {
            DB::transaction(function () use ($grant, $entitlements) {
                $user = $grant->user()->lockForUpdate()->first();
                $over = $grant->ends_at->isPast();
                $grant->update($over ? ['ended_at' => now()] : ['applied_at' => now()]);

                if ($user) {
                    $entitlements->recompute($user, $over ? $grant : null);
                }
            });
        }

        return self::SUCCESS;
    }
}
