<?php

namespace App\Services\Platforms;

use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Support\TikTokOptionRules;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class TikTokPublishService implements PublishServiceContract
{
    /**
     * Maximum size for a single-chunk upload (64 MB).
     * Files larger than this must be uploaded in multiple chunks (5–64 MB each;
     * only the last one may be bigger, up to 128 MB).
     */
    private const MAX_SINGLE_CHUNK = 64 * 1024 * 1024;

    /**
     * Size of each chunk for multi-part uploads (10 MB).
     */
    private const CHUNK_SIZE = 10 * 1024 * 1024;

    /**
     * How long the signed media links stay valid. TikTok may take up to 1 hour to
     * download a file, and it can start late.
     */
    private const PULL_URL_TTL_HOURS = 6;

    public function __construct(private TikTokService $tikTokService) {}

    /**
     * Route to the correct posting mode based on the post's media:
     *  - image slides → PHOTO mode carousel (always PULL_FROM_URL)
     *  - single video → FILE_UPLOAD or PULL_FROM_URL (services.tiktok.video_upload_method)
     *
     * Both then poll /v2/post/publish/status/fetch/ until PUBLISH_COMPLETE or failure.
     *
     * Capability validation (no mixing, max 1 video, ≤35 images) has already run
     * in SchedulePostJob before we get here.
     */
    public function publish(PostTarget $target): array
    {
        $media = $target->post->media()->orderBy('position')->get();

        $hasImages = $media->contains(fn ($m) => $m->type === 'image');
        $settings = $this->resolvePostSettings($target, $media);

        if ($hasImages) {
            return $this->publishPhotos($target, $media, $settings);
        }

        return $this->publishVideo($target, $media, $settings);
    }

    /**
     * The privacy, interaction and disclosure fields to send, checked against the
     * creator's current TikTok settings: they may have changed since scheduling.
     *
     * @return array{privacy_level: string, disable_comment: bool, disable_duet: bool, disable_stitch: bool, brand_content_toggle: bool, brand_organic_toggle: bool}
     *
     * @throws PermanentPublishException with a message for the user
     */
    private function resolvePostSettings(PostTarget $target, $media): array
    {
        $options = $target->platform_options ?? [];

        $errors = TikTokOptionRules::errors($options);
        if (! empty($errors)) {
            throw new PermanentPublishException(implode(' ', $errors));
        }

        try {
            $creator = $this->tikTokService->getCreatorInfo($target->socialAccount);
        } catch (TikTokApiException $e) {
            if ($e->creatorCannotPost()) {
                throw new PermanentPublishException(TikTokApiException::CANNOT_POST_MESSAGE, previous: $e);
            }

            throw $e;
        }

        if (! in_array($options['privacy_level'], $creator['privacy_level_options'] ?? [], true)) {
            throw new PermanentPublishException(
                'مستوى الخصوصية المختار لم يعد متاحاً لهذا الحساب على TikTok. يرجى اختيار مستوى آخر وإعادة الجدولة. '.
                '(The selected privacy level is no longer available for this TikTok account. Please choose another one and reschedule.)'
            );
        }

        $video = $media->firstWhere('type', 'video');
        $duration = (int) ($video?->duration ?: $target->post->duration);
        $maxDuration = (int) ($creator['max_video_post_duration_sec'] ?? 0);
        if ($video && $maxDuration > 0 && $duration > $maxDuration) {
            throw new PermanentPublishException(
                "مدة الفيديو ({$duration} ثانية) تتجاوز الحد المسموح به لهذا الحساب على TikTok ({$maxDuration} ثانية). ".
                "(The video is {$duration} seconds long; this TikTok account can post up to {$maxDuration} seconds.)"
            );
        }

        // An interaction is on only if the user explicitly allowed it and the
        // creator hasn't turned it off in TikTok.
        $disabled = fn (string $interaction) => (bool) ($options["disable_{$interaction}"] ?? true)
            || ($creator["{$interaction}_disabled"] ?? false);

        return [
            'privacy_level' => $options['privacy_level'],
            'disable_comment' => $disabled('comment'),
            'disable_duet' => $disabled('duet'),
            'disable_stitch' => $disabled('stitch'),
            'brand_content_toggle' => (bool) ($options['brand_content_toggle'] ?? false),
            'brand_organic_toggle' => (bool) ($options['brand_organic_toggle'] ?? false),
        ];
    }

    /**
     * Publish an ordered set of images as a TikTok photo carousel.
     *
     * TikTok's PHOTO mode only supports PULL_FROM_URL, so we hand TikTok a
     * time-limited signed URL for each slide (served by MediaProxyController on
     * our own API domain) and let it pull them. The host must be a domain you
     * have verified for URL ownership in the TikTok Developer Portal — which is
     * why we route through our own domain rather than R2's S3 endpoint.
     */
    private function publishPhotos(PostTarget $target, $media, array $settings): array
    {
        $post = $target->post;
        $account = $target->socialAccount;
        $accessToken = $account->access_token;
        $options = $target->platform_options ?? [];

        $caption = $this->resolveCaption($post);

        $imageUrls = $media
            ->where('type', 'image')
            ->sortBy('position')
            ->map(fn ($m) => $this->resolvePullUrl($m))
            ->filter()
            ->values()
            ->all();

        if (empty($imageUrls)) {
            throw new \RuntimeException('No image URLs could be resolved for the TikTok carousel.');
        }

        $initPayload = [
            'post_info' => [
                'title' => $post->title ?? '',
                'description' => $caption ?? '',
                'privacy_level' => $settings['privacy_level'],
                'disable_comment' => $settings['disable_comment'],
                'auto_add_music' => (bool) ($options['auto_add_music'] ?? true),
                'brand_content_toggle' => $settings['brand_content_toggle'],
                'brand_organic_toggle' => $settings['brand_organic_toggle'],
            ],
            'source_info' => [
                'source' => 'PULL_FROM_URL',
                'photo_cover_index' => (int) ($options['photo_cover_index'] ?? 0),
                'photo_images' => $imageUrls,
            ],
            'post_mode' => 'DIRECT_POST',
            'media_type' => 'PHOTO',
        ];

        $response = Http::withToken($accessToken)
            ->withHeaders(['Content-Type' => 'application/json; charset=UTF-8'])
            ->post('https://open.tiktokapis.com/v2/post/publish/content/init/', $initPayload);

        if ($response->failed() || $response->json('error.code') !== 'ok') {
            $errorCode = $response->json('error.code');
            $errorMessage = $response->json('error.message') ?? $response->body();

            if ($errorCode === 'unaudited_client_can_only_post_to_private_accounts') {
                $errorMessage = "Your TikTok Developer App is in 'Development/Unaudited' status and can only post to private accounts. Please set your TikTok account to Private, use a sandbox account, or submit your App for verification.";
            }

            $this->logError('TikTok photo publish init failed', [
                'target_id' => $target->id,
                'error' => $errorMessage,
                'raw_code' => $errorCode,
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
                'image_count' => count($imageUrls),
            ]);
            throw new \RuntimeException("TikTok photo publish init failed: {$errorMessage}");
        }

        $publishId = $response->json('data.publish_id');

        if (! $publishId) {
            throw new \RuntimeException(
                'TikTok did not return a publish_id for the photo post. Response: '.$response->body()
            );
        }

        Log::info('TikTok photo carousel initiated (PULL_FROM_URL)', [
            'target_id' => $target->id,
            'publish_id' => $publishId,
            'image_count' => count($imageUrls),
        ]);

        // TikTok pulls the images asynchronously; reuse the shared status poller.
        $this->markProcessing($target, $publishId);
        $pollResult = $this->pollStatus($accessToken, $publishId, $target->id);

        return [
            'id' => $publishId,
            'status' => $pollResult['status'],
            'real_id' => $pollResult['real_id'],
        ];
    }

    /**
     * TikTok has everything it needs: show "processing" from here on. Keeping the
     * publish_id also lets postar:check-processing-posts finish the post if this
     * worker stops.
     */
    private function markProcessing(PostTarget $target, string $publishId): void
    {
        $target->update(['status' => 'processing', 'platform_post_id' => $publishId]);
    }

    /**
     * Build the URL TikTok will pull a photo or video from.
     *
     * Returns a short-lived signed link on our own API domain (see the
     * `media.raw` route / MediaProxyController). We deliberately do NOT use the
     * media's presigned R2 URL: that lives on `*.r2.cloudflarestorage.com`, a
     * domain we cannot verify for URL ownership, which TikTok rejects.
     *
     * @throws \RuntimeException if the app is configured with a host TikTok can
     *                           never reach (e.g. localhost, or plain http), so the
     *                           failure is actionable instead of a cryptic TikTok error.
     */
    private function resolvePullUrl(PostMedia $media): ?string
    {
        if (! $media->path) {
            return null;
        }

        $url = URL::temporarySignedRoute('media.raw', now()->addHours(self::PULL_URL_TTL_HOURS), ['media' => $media->id]);

        $host = parse_url($url, PHP_URL_HOST);

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || ! str_starts_with($url, 'https://')) {
            throw new \RuntimeException(
                "TikTok cannot pull media from \"{$host}\". Set APP_URL to a public https domain ".
                'that is verified for URL ownership in your TikTok Developer Portal.'
            );
        }

        return $url;
    }

    /**
     * Publish a single video, by the method set in services.tiktok.video_upload_method.
     */
    private function publishVideo(PostTarget $target, $media, array $settings): array
    {
        if (strtoupper((string) config('services.tiktok.video_upload_method')) === 'PULL_FROM_URL') {
            return $this->publishVideoFromUrl($target, $media->firstWhere('type', 'video'), $settings);
        }

        return $this->publishVideoFile($target, $settings);
    }

    /**
     * PULL_FROM_URL: give TikTok a signed link on our domain and let it download the video.
     */
    private function publishVideoFromUrl(PostTarget $target, ?PostMedia $video, array $settings): array
    {
        $videoUrl = $video ? $this->resolvePullUrl($video) : null;
        if (! $videoUrl) {
            throw new \RuntimeException("Video file not found for post {$target->post_id}.");
        }

        $data = $this->initVideo($target, $settings, [
            'source' => 'PULL_FROM_URL',
            'video_url' => $videoUrl,
        ]);

        return $this->awaitVideo($target, $data['publish_id']);
    }

    /**
     * FILE_UPLOAD: send the video's bytes to the upload URL TikTok returns.
     */
    private function publishVideoFile(PostTarget $target, array $settings): array
    {
        $localPath = $this->resolveVideoPath($target->post);

        try {
            $fileSize = filesize($localPath);

            Log::info('TikTok publish: resolved video file', [
                'target_id' => $target->id,
                'path' => $localPath,
                'size_mb' => round($fileSize / 1024 / 1024, 2),
            ]);

            $plan = self::chunkPlan((int) $fileSize);

            $data = $this->initVideo($target, $settings, [
                'source' => 'FILE_UPLOAD',
                'video_size' => $fileSize,
                'chunk_size' => $plan['chunk_size'],
                'total_chunk_count' => $plan['total_chunk_count'],
            ]);

            if (empty($data['upload_url'])) {
                throw new \RuntimeException('TikTok did not return an upload_url.');
            }

            $this->uploadVideoFile($data['upload_url'], $localPath, $fileSize, $plan['ranges'], $target->id);
        } finally {
            // Clean up temporary file downloaded from R2
            if (str_starts_with($localPath, sys_get_temp_dir()) && file_exists($localPath)) {
                @unlink($localPath);
            }
        }

        return $this->awaitVideo($target, $data['publish_id']);
    }

    /**
     * How a file is split for FILE_UPLOAD. The chunk count is rounded down and the
     * last chunk carries the remainder, as TikTok requires:
     * https://developers.tiktok.com/doc/content-posting-api-media-transfer-guide
     *
     * Ranges are [first byte, last byte], inclusive.
     *
     * @return array{chunk_size: int, total_chunk_count: int, ranges: array<int, array{0: int, 1: int}>}
     */
    public static function chunkPlan(int $fileSize): array
    {
        if ($fileSize <= 0) {
            throw new \RuntimeException('The video file is empty.');
        }

        $chunkSize = $fileSize <= self::MAX_SINGLE_CHUNK ? $fileSize : self::CHUNK_SIZE;
        $count = intdiv($fileSize, $chunkSize);

        $ranges = [];
        for ($i = 0; $i < $count; $i++) {
            $isLast = $i === $count - 1;
            $ranges[] = [$i * $chunkSize, $isLast ? $fileSize - 1 : ($i + 1) * $chunkSize - 1];
        }

        return ['chunk_size' => $chunkSize, 'total_chunk_count' => $count, 'ranges' => $ranges];
    }

    /**
     * POST /v2/post/publish/video/init/ → publish_id (and upload_url for FILE_UPLOAD).
     */
    private function initVideo(PostTarget $target, array $settings, array $sourceInfo): array
    {
        $post = $target->post;
        $accessToken = $target->socialAccount->access_token;
        $options = $target->platform_options ?? [];

        $postInfo = ['title' => $this->resolveCaption($post)] + $settings;

        if (isset($options['video_cover_timestamp_ms'])) {
            $postInfo['video_cover_timestamp_ms'] = (int) $options['video_cover_timestamp_ms'];
        }

        $initPayload = [
            'post_info' => $postInfo,
            'source_info' => $sourceInfo,
        ];

        $response = Http::withToken($accessToken)
            ->withHeaders(['Content-Type' => 'application/json; charset=UTF-8'])
            ->post('https://open.tiktokapis.com/v2/post/publish/video/init/', $initPayload);

        if ($response->failed() || $response->json('error.code') !== 'ok') {
            $errorCode = $response->json('error.code');
            $errorMessage = $response->json('error.message') ?? $response->body();

            if ($errorCode === 'unaudited_client_can_only_post_to_private_accounts') {
                $errorMessage = "Your TikTok Developer App is in 'Development/Unaudited' status and can only post to private accounts. Please set your TikTok account to Private in settings, use a sandbox/testing account, or submit your App for verification on the TikTok Developer Portal.";
            }

            $this->logError('TikTok publish init failed', [
                'target_id' => $target->id,
                'error' => $errorMessage,
                'raw_code' => $errorCode,
                'status' => $response->status(),
                'body' => $response->json() ?? $response->body(),
                // The signed video_url gives access to the file: keep it out of the logs.
                'payload' => ['source_info' => array_diff_key($sourceInfo, ['video_url' => null])] + $initPayload,
            ]);
            throw new \RuntimeException("TikTok publish init failed: {$errorMessage}");
        }

        if (! $response->json('data.publish_id')) {
            throw new \RuntimeException('TikTok did not return a publish_id. Response: '.$response->body());
        }

        Log::info("TikTok publish initiated ({$sourceInfo['source']})", [
            'target_id' => $target->id,
            'publish_id' => $response->json('data.publish_id'),
        ]);

        return $response->json('data');
    }

    private function awaitVideo(PostTarget $target, string $publishId): array
    {
        $this->markProcessing($target, $publishId);
        $pollResult = $this->pollStatus($target->socialAccount->access_token, $publishId, $target->id);

        return [
            'id' => $publishId,
            'status' => $pollResult['status'],
            'real_id' => $pollResult['real_id'],
        ];
    }

    /**
     * Resolve the TikTok caption. Captions may be stored as a JSON map of
     * per-platform text; pull the TikTok entry when present.
     */
    private function resolveCaption($post): string
    {
        $caption = $post->caption;
        $decoded = json_decode((string) $caption, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded['tiktok'] ?? '';
        }

        return (string) ($caption ?? $post->title ?? '');
    }

    /**
     * Resolve the absolute local path to the video file.
     * Falls back from video_path → video_url parsing.
     *
     * @throws \RuntimeException if the file cannot be found on disk
     */
    private function resolveVideoPath($post): string
    {
        // Preferred: use the relative storage path
        if ($post->video_path) {
            $absolutePath = Storage::disk('public')->path($post->video_path);
            if (file_exists($absolutePath)) {
                return $absolutePath;
            }

            if (Storage::disk('r2')->exists($post->video_path)) {
                // Streamed, so a 150 MB video never has to fit in memory.
                $tempPath = tempnam(sys_get_temp_dir(), 'postar_video_');
                file_put_contents($tempPath, Storage::disk('r2')->readStream($post->video_path));

                return $tempPath;
            }
        }

        throw new \RuntimeException(
            "Video file not found on disk or R2 for post {$post->id}. ".
            "video_path: {$post->video_path}"
        );
    }

    /**
     * Upload the video binary to TikTok's upload URL: one PUT per range, in order,
     * exactly as declared at init (see chunkPlan).
     *
     * @param  array<int, array{0: int, 1: int}>  $ranges  [first byte, last byte]
     */
    private function uploadVideoFile(
        string $uploadUrl,
        string $filePath,
        int $fileSize,
        array $ranges,
        string $targetId
    ): void {
        $totalChunks = count($ranges);
        $handle = fopen($filePath, 'rb');
        if (! $handle) {
            throw new \RuntimeException("Cannot open video file: {$filePath}");
        }

        try {
            foreach ($ranges as $chunk => [$firstByte, $lastByte]) {
                $length = $lastByte - $firstByte + 1;
                $data = stream_get_contents($handle, $length, $firstByte);

                if ($data === false || strlen($data) !== $length) {
                    throw new \RuntimeException("Could not read bytes {$firstByte}-{$lastByte} of the video file.");
                }

                $response = Http::timeout(300)->withHeaders([
                    'Content-Type' => 'video/mp4',
                    'Content-Range' => "bytes {$firstByte}-{$lastByte}/{$fileSize}",
                ])->withBody($data, 'video/mp4')
                    ->put($uploadUrl);

                if ($response->failed()) {
                    $this->logError('TikTok video chunk upload failed', [
                        'target_id' => $targetId,
                        'chunk' => $chunk + 1,
                        'of' => $totalChunks,
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]);
                    throw new \RuntimeException(
                        'TikTok chunk upload failed (chunk '.($chunk + 1).
                        "/{$totalChunks}) with HTTP {$response->status()}"
                    );
                }

                Log::info('TikTok chunk uploaded', [
                    'target_id' => $targetId,
                    'chunk' => $chunk + 1,
                    'of' => $totalChunks,
                ]);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Poll TikTok's status endpoint until the video is PUBLISH_COMPLETE or failed.
     * Max ~60 seconds of polling (6 attempts × 10s sleep).
     * Returns 'published' or 'processing' (if we hit the attempt limit).
     */
    private function pollStatus(
        string $accessToken,
        string $publishId,
        string $targetId,
        int $maxAttempts = 6
    ): array {
        // Terminal failure statuses defined by TikTok's API
        $failureStatuses = [
            'FAILED',
            'PUBLISH_FAILED',
            'VIDEO_PULL_FAILED',
            'SPAM_RISK_TOO_MANY_POSTS',
            'SPAM_RISK_USER_BANNED_FROM_POSTING',
            'BLOCKED_BY_CREATOR',
            'AUDITED_FAILED_MUSIC',
            'AUDITED_FAILED_GENERAL',
        ];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            if ($attempt > 1) {
                sleep(10);  // Longer sleep: upload processing takes time
            }

            $response = Http::withToken($accessToken)
                ->post('https://open.tiktokapis.com/v2/post/publish/status/fetch/', [
                    'publish_id' => $publishId,
                ]);

            if ($response->failed()) {
                $this->logError('TikTok status poll request failed', [
                    'target_id' => $targetId,
                    'publish_id' => $publishId,
                    'attempt' => $attempt,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                continue;
            }

            $status = $response->json('data.status');

            Log::info('TikTok publish status polled', [
                'target_id' => $targetId,
                'publish_id' => $publishId,
                'status' => $status,
                'attempt' => $attempt,
            ]);

            if ($status === 'PUBLISH_COMPLETE') {
                $postIds = $response->json('data.publicaly_available_post_id', []);
                $realPostId = ! empty($postIds) ? $postIds[0] : null;

                return [
                    'status' => 'published',
                    'real_id' => $realPostId,
                ];
            }

            if (in_array($status, $failureStatuses)) {
                $reason = $response->json('data.fail_reason') ?? $status;
                
                $this->logError('TikTok publish failed during status polling', [
                    'target_id' => $targetId,
                    'publish_id' => $publishId,
                    'status' => $status,
                    'fail_reason' => $reason,
                    'response_body' => $response->json(),
                ]);

                throw new \RuntimeException("TikTok publish failed: {$reason}");
            }

            // PROCESSING_DOWNLOAD / PROCESSING_UPLOAD — still in progress
        }

        // Exhausted all attempts — video is still being processed by TikTok
        Log::warning('TikTok publish still processing after max poll attempts', [
            'target_id' => $targetId,
            'publish_id' => $publishId,
        ]);

        return [
            'status' => 'processing',
            'real_id' => null,
        ];
    }

    /**
     * Log detailed error information to standard Log and dedicated tiktok.log file.
     */
    private function logError(string $message, array $context = []): void
    {
        Log::error($message, $context);

        try {
            $logPath = storage_path('logs/tiktok.log');
            $logData = json_encode([
                'timestamp' => now()->toIso8601String(),
                'message' => $message,
                'context' => $context,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            file_put_contents($logPath, $logData . PHP_EOL . str_repeat('=', 80) . PHP_EOL, FILE_APPEND);
        } catch (\Exception $e) {
            // Silently ignore log write failures to avoid failing the application flow
        }
    }
}
