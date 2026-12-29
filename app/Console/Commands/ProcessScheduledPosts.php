<?php

namespace App\Console\Commands;

use App\Jobs\SchedulePostJob;
use App\Models\PostTarget;
use App\Models\UserRestriction;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class ProcessScheduledPosts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'postar:publish-scheduled';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Find pending scheduled post targets and dispatch publishing jobs';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Checking for due scheduled posts...');

        // Posts of suspended or banned accounts are held until the restriction ends.
        $restricted = UserRestriction::active()->select('user_id');

        $dueTargets = PostTarget::where('status', 'pending')
            ->whereNull('deferred_until')
            ->whereHas('post', function ($query) use ($restricted) {
                $query->where('status', 'scheduled')
                    ->whereNotIn('user_id', $restricted)
                    ->whereNotNull('scheduled_at')
                    ->where('scheduled_at', '<=', now());
            })
            ->get();
        $deferredTargets = $this->dueDeferredTargets();

        if ($dueTargets->isEmpty() && $deferredTargets->isEmpty()) {
            $this->info('No pending posts due for publishing.');

            return;
        }

        $count = $dueTargets->count() + $deferredTargets->count();
        $this->info("Found {$count} target(s). Dispatching jobs...");

        foreach ($dueTargets as $target) {
            // Dispatch without delay; it's already due.
            SchedulePostJob::dispatch($target->id);
            $this->info("Dispatched job for target ID: {$target->id}");
        }

        foreach ($deferredTargets as $target) {
            $this->dispatchDeferred($target);
        }

        $this->info('Done.');
    }

    /**
     * Targets put off by a platform quota whose waiting time is over. Their post is
     * already 'publishing' (a target is pending), so the main query can't see them.
     */
    private function dueDeferredTargets(): Collection
    {
        return PostTarget::where('status', 'pending')
            ->where('deferred_until', '<=', now())
            ->whereHas('post', function ($query) {
                $query->whereIn('status', ['scheduled', 'publishing'])
                    ->whereNotIn('user_id', UserRestriction::active()->select('user_id'))
                    ->where('scheduled_at', '<=', now());
            })
            ->get();
    }

    /**
     * Clearing deferred_until is the claim: only the run that clears it dispatches
     * the target, so each deferral is picked up exactly once.
     */
    private function dispatchDeferred(PostTarget $target): void
    {
        $claimed = PostTarget::whereKey($target->id)
            ->where('status', 'pending')
            ->where('deferred_until', '<=', now())
            ->update(['deferred_until' => null, 'deferred_reason' => null]);

        if (! $claimed) {
            return;
        }

        try {
            SchedulePostJob::dispatch($target->id);
            $this->info("Dispatched deferred job for target ID: {$target->id}");
        } catch (\Throwable $e) {
            // Not queued: give the claim back so the next run tries again.
            PostTarget::whereKey($target->id)
                ->where('status', 'pending')
                ->whereNull('deferred_until')
                ->update([
                    'deferred_until' => $target->deferred_until,
                    'deferred_reason' => $target->deferred_reason,
                ]);

            report($e);
        }
    }
}
