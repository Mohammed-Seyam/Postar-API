<?php

namespace App\Services;

use App\Models\PostAnalytics;
use App\Models\PostTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class YouTubeAnalyticsService
{
    private YouTubeService $youtubeService;

    public function __construct(YouTubeService $youtubeService)
    {
        $this->youtubeService = $youtubeService;
    }



    /**
     * Fetch analytics for a batch of YouTube post targets (max 50)
     *
     * @param  Collection  $targets  Collection of PostTarget models
     * @param  string  $accessToken  Decrypted access token for the user
     */
    public function fetchAnalyticsBatch(Collection $targets, string $accessToken): void
    {
        if ($targets->isEmpty()) {
            return;
        }

        $videoIds = $targets->pluck('platform_post_id')->filter()->toArray();

        if (empty($videoIds)) {
            return;
        }

        try {
            $response = Http::withToken($accessToken)
                ->get('https://www.googleapis.com/youtube/v3/videos', [
                    'part' => 'statistics',
                    'id' => implode(',', $videoIds),
                ]);

            if ($response->failed()) {
                $errorMessage = $response->body();
                Log::error('YouTube analytics batch query failed', [
                    'message' => $errorMessage,
                ]);

                $this->markBatchWithError($targets, "YouTube API error: {$errorMessage}");

                return;
            }

            $items = $response->json('items', []);
            $itemsMap = [];
            foreach ($items as $item) {
                if (isset($item['id'])) {
                    $itemsMap[$item['id']] = $item['statistics'] ?? [];
                }
            }

            foreach ($targets as $target) {
                $platformPostId = $target->platform_post_id;

                if (isset($itemsMap[$platformPostId])) {
                    $statistics = $itemsMap[$platformPostId];

                    PostAnalytics::updateOrCreate(
                        [
                            'post_target_id' => $target->id,
                            'platform' => 'youtube',
                        ],
                        [
                            'views' => $statistics['viewCount'] ?? 0,
                            'likes' => $statistics['likeCount'] ?? 0,
                            'comments' => $statistics['commentCount'] ?? 0,
                            'shares' => 0,
                            'fetched_at' => now(),
                        ]
                    );

                    $target->update([
                        'analytics_fetched_at' => now(),
                        'analytics_error' => null,
                    ]);
                } else {
                    $target->update([
                        'analytics_error' => 'Video not found on YouTube',
                    ]);
                }
            }

        } catch (\Throwable $e) {
            Log::error('YouTube analytics batch query exception', [
                'error' => $e->getMessage(),
            ]);
            $this->markBatchWithError($targets, 'Exception: '.$e->getMessage());
        }
    }

    /**
     * Advanced YouTube analytics (Pro): watch time, average view duration,
     * average percentage viewed and subscribers gained per video, from the
     * YouTube Analytics API. Needs the optional yt-analytics.readonly scope;
     * accounts connected before it was requested are skipped quietly (the
     * basic statistics above keep working) until the user reconnects.
     *
     * @param  Collection  $targets  PostTargets of one YouTube account
     */
    public function fetchAdvancedBatch(Collection $targets, string $accessToken, ?string $grantedScopes = null): void
    {
        if ($targets->isEmpty()) {
            return;
        }

        if ($grantedScopes !== null && $grantedScopes !== ''
            && ! str_contains($grantedScopes, YouTubeService::ANALYTICS_SCOPE)) {
            return;
        }

        $byVideoId = $targets->filter(fn ($t) => $t->platform_post_id)->keyBy('platform_post_id');
        if ($byVideoId->isEmpty()) {
            return;
        }

        $earliest = $targets->min('published_at');
        $startDate = ($earliest ? \Carbon\Carbon::parse($earliest) : now()->subDays(90))->format('Y-m-d');

        try {
            $response = Http::withToken($accessToken)
                ->get('https://youtubeanalytics.googleapis.com/v2/reports', [
                    'ids' => 'channel==MINE',
                    'startDate' => $startDate,
                    'endDate' => now()->format('Y-m-d'),
                    'metrics' => 'estimatedMinutesWatched,averageViewDuration,averageViewPercentage,subscribersGained',
                    'dimensions' => 'video',
                    'filters' => 'video=='.implode(',', $byVideoId->keys()->all()),
                    'maxResults' => 200,
                ]);

            if ($response->failed()) {
                // 401/403 = scope not granted on this connection; not worth surfacing as an error.
                Log::info('YouTube advanced analytics unavailable', [
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 500),
                ]);

                return;
            }

            // Columns come back in the order requested: video, then the metrics.
            foreach ($response->json('rows', []) as $row) {
                [$videoId, $minutes, $avgSeconds, $avgPercent, $subs] = array_pad($row, 5, 0);
                $target = $byVideoId->get($videoId);
                if (! $target) {
                    continue;
                }

                PostAnalytics::updateOrCreate(
                    ['post_target_id' => $target->id, 'platform' => 'youtube'],
                    [
                        'watch_time_minutes' => (int) round((float) $minutes),
                        'avg_watch_time_ms' => (int) round((float) $avgSeconds * 1000),
                        'avg_view_percentage' => round((float) $avgPercent, 2),
                        'subscribers_gained' => (int) $subs,
                        'advanced_fetched_at' => now(),
                    ]
                );
            }
        } catch (\Throwable $e) {
            Log::warning('YouTube advanced analytics exception', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Mark all targets in this batch with a specific error
     */
    private function markBatchWithError(Collection $targets, string $error): void
    {
        foreach ($targets as $target) {
            $target->update([
                'analytics_error' => substr($error, 0, 500),
            ]);
        }
    }
}
