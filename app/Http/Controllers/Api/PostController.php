<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StorePostRequest;
use App\Http\Requests\UpdatePostRequest;
use App\Jobs\SchedulePostJob;
use App\Models\Post;
use App\Services\Platforms\PlatformCapabilities;
use App\Support\TargetAccountResolver;
use App\Support\TargetResolutionException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PostController extends Controller
{
    public function __construct(private readonly TargetAccountResolver $resolver) {}

    public function index(Request $request)
    {
        // Per-video metrics are part of the analytics dashboard, a Pro feature.
        $relations = ['media', 'targets.socialAccount'];
        if (($request->user()->plan?->analytics_days ?? 0) > 0) {
            $relations[] = 'targets.analytics';
        }

        $query = $request->user()->posts()->with($relations)->latest();

        if ($request->has('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->has('date') && ! empty($request->query('date'))) {
            $query->whereDate('scheduled_at', $request->query('date'));
        }

        if ($request->has('month') && ! empty($request->query('month'))) {
            $month = $request->query('month');
            $query->whereYear('scheduled_at', substr($month, 0, 4))
                ->whereMonth('scheduled_at', substr($month, 5, 2));
        }

        if ($request->has('day') && ! empty($request->query('day'))) {
            $query->whereDay('scheduled_at', $request->query('day'));
        }

        if ($request->has('platform') && ! empty($request->query('platform'))) {
            $platform = $request->query('platform');
            $query->whereHas('targets.socialAccount', function ($q) use ($platform) {
                $q->where('platform', $platform);
            });
        }

        if ($request->filled('social_account_id')) {
            $accountId = (int) $request->query('social_account_id');
            $query->whereHas('targets', fn ($q) => $q->where('social_account_id', $accountId));
        }

        if ($request->has('search') && ! empty($request->query('search'))) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('caption', 'like', "%{$search}%");
            });
        }

        $posts = $query->paginate(20);

        return response()->json($posts);
    }

    public function store(StorePostRequest $request)
    {
        $validated = $request->validated();

        $user = $request->user();

        // Resolve the request to the exact social accounts to publish to
        // (social_account_ids, or legacy platforms[] when unambiguous).
        try {
            $accounts = $this->resolver->resolve(
                $user,
                $validated['social_account_ids'] ?? null,
                $validated['platforms'] ?? null,
            );
        } catch (TargetResolutionException $e) {
            Log::warning('Post targets could not be resolved', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return $e->toResponse();
        }

        // Ensure the post (video) belongs to this user
        $post = $user->posts()->with('media')->findOrFail($validated['video_id']);

        $this->resolver->validateTikTokOptions($accounts, $validated);

        // Persist any requested slide order before validating/publishing.
        if (! empty($validated['media_order'])) {
            $this->applyMediaOrder($post, $validated['media_order']);
            $post->load('media');
        }

        $media = $post->media;

        // Pre-flight: a post must carry at least one media item.
        if ($media->isEmpty()) {
            return response()->json([
                'error' => 'This post has no media. Please upload at least one file.',
            ], 422);
        }

        // Pre-flight: verify each media file actually exists on disk before scheduling.
        foreach ($media as $item) {
            $exists = $item->path
                && (Storage::disk('r2')->exists($item->path) || Storage::disk('public')->exists($item->path));

            if (! $exists) {
                Log::error('422 Error: Media file not found on disk', ['path' => $item->path, 'user_id' => $user->id]);

                return response()->json([
                    'error' => 'One or more media files were not found. Please re-upload.',
                ], 422);
            }
        }

        // Pre-flight: the media set must satisfy every selected platform's capabilities.
        $capabilityErrors = [];
        foreach ($accounts->pluck('platform')->unique() as $platform) {
            $errors = PlatformCapabilities::validate($platform, $media);
            if (! empty($errors)) {
                $capabilityErrors[$platform] = $errors;
            }
        }

        if (! empty($capabilityErrors)) {
            return response()->json([
                'error' => 'The selected media is not compatible with one or more platforms.',
                'platform_errors' => $capabilityErrors,
            ], 422);
        }

        DB::beginTransaction();
        try {
            $isImmediate = empty($validated['publish_at']);

            // Update post scheduling details
            $post->update([
                'title' => $request->has('title') ? $validated['title'] : $post->title,
                'caption' => $request->has('caption') ? $validated['caption'] : $post->caption,
                'scheduled_at' => $isImmediate ? now() : $validated['publish_at'],
                'status' => 'scheduled',
            ]);

            // Remove any stale pending targets for accounts not included in this request
            $post->targets()
                ->where('status', 'pending')
                ->whereNotIn('social_account_id', $accounts->pluck('id'))
                ->delete();

            foreach ($accounts as $account) {
                $target = $post->targets()->updateOrCreate(
                    ['social_account_id' => $account->id],
                    [
                        'status' => 'pending',
                        'error_message' => null,
                        'deferred_until' => null,
                        'deferred_reason' => null,
                        'platform_post_id' => null,
                        'published_at' => null,
                        'platform_options' => $this->resolver->optionsFor($account, $validated),
                    ]
                );

                if (class_exists(SchedulePostJob::class)) {
                    if ($isImmediate) {
                        SchedulePostJob::dispatch($target->id);
                    } else {
                        SchedulePostJob::dispatch($target->id)->delay($post->scheduled_at);
                    }
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Post scheduled successfully.',
                'post' => $post->load('targets.socialAccount'),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['error' => 'Scheduling failed.', 'details' => $e->getMessage()], 500);
        }
    }

    /**
     * Rewrite slide positions to match the given ordered list of media ids.
     * Ids not belonging to the post are ignored; missing ids keep their order.
     */
    private function applyMediaOrder(Post $post, array $orderedIds): void
    {
        $ownedIds = $post->media->pluck('id')->all();
        $ordered = array_values(array_filter($orderedIds, fn ($id) => in_array($id, $ownedIds, true)));

        if (empty($ordered)) {
            return;
        }

        // Append any owned media the client didn't mention, preserving current order.
        foreach ($post->media->sortBy('position') as $item) {
            if (! in_array($item->id, $ordered, true)) {
                $ordered[] = $item->id;
            }
        }

        DB::transaction(function () use ($post, $ordered) {
            // Two-phase to avoid unique(post_id, position) collisions mid-swap.
            foreach ($ordered as $index => $mediaId) {
                $post->media()->where('id', $mediaId)->update(['position' => 1000 + $index]);
            }
            foreach ($ordered as $index => $mediaId) {
                $post->media()->where('id', $mediaId)->update(['position' => $index]);
            }
        });
    }

    public function update(UpdatePostRequest $request, $id)
    {
        $validated = $request->validated();

        $post = Post::findOrFail($id);
        $this->authorize('update', $post);

        $user = $request->user();

        // Targets change only when the client sends them (ids, or legacy platform).
        $accounts = null;
        if (! empty($validated['social_account_ids']) || ! empty($validated['platform'])) {
            try {
                $accounts = $this->resolver->resolve(
                    $user,
                    $validated['social_account_ids'] ?? null,
                    ! empty($validated['platform']) ? [$validated['platform']] : null,
                );
            } catch (TargetResolutionException $e) {
                return $e->toResponse();
            }

            $this->resolver->validateTikTokOptions($accounts, $validated, $post);
        }

        DB::beginTransaction();
        try {
            $post->update([
                'title' => $request->has('title') ? $validated['title'] : $post->title,
                'caption' => $request->has('caption') ? $validated['caption'] : $post->caption,
                'scheduled_at' => $request->has('publish_at') ? $validated['publish_at'] : $post->scheduled_at,
            ]);

            if ($accounts !== null) {
                $this->syncPendingTargets($post, $accounts, $validated);
            }

            DB::commit();

            return response()->json([
                'message' => 'Schedule updated successfully.',
                'post' => $post->load('targets.socialAccount'),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['error' => 'Update failed.', 'details' => $e->getMessage()], 500);
        }
    }

    /**
     * Make the post's not-yet-published targets match $accounts:
     *  - pending targets for accounts no longer selected are deleted;
     *  - selected accounts get a pending target (created, or options refreshed);
     *  - targets that already left "pending" (publishing, published, failed) are
     *    never touched, so editing a post can't republish it.
     * The scheduler (postar:publish-scheduled) dispatches new pending targets.
     */
    private function syncPendingTargets(Post $post, Collection $accounts, array $validated): void
    {
        $post->targets()
            ->where('status', 'pending')
            ->whereNotIn('social_account_id', $accounts->pluck('id'))
            ->delete();

        $existing = $post->targets()->get()->keyBy('social_account_id');

        foreach ($accounts as $account) {
            $target = $existing->get($account->id);

            if ($target && $target->status !== 'pending') {
                continue;
            }

            $options = $this->resolver->optionsFor($account, $validated);

            if ($target) {
                if ($options !== null) {
                    $target->update(['platform_options' => $options]);
                }

                continue;
            }

            $post->targets()->create([
                'social_account_id' => $account->id,
                'status' => 'pending',
                'platform_options' => $options,
            ]);
        }
    }

    public function show(Request $request, $id)
    {
        $post = Post::with('media', 'targets.socialAccount', 'targets.analytics')->findOrFail($id);
        $this->authorize('view', $post);

        return response()->json(['data' => $post]);
    }

    public function destroy(Request $request, $id)
    {
        $post = Post::findOrFail($id);
        $this->authorize('delete', $post);

        DB::beginTransaction();
        try {
            // Delete all pending targets
            $post->targets()->where('status', 'pending')->delete();

            // Reset post status and schedule
            $post->update([
                'scheduled_at' => null,
                'status' => 'draft',
            ]);

            DB::commit();

            return response()->json(['message' => 'Schedule removed successfully.']);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json(['error' => 'Failed to remove schedule.', 'details' => $e->getMessage()], 500);
        }
    }
}
