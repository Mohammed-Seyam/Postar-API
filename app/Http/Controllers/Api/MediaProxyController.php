<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PostMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MediaProxyController extends Controller
{
    /**
     * Publicly stream a post-media object over our own (verifiable) domain.
     *
     * TikTok's PULL_FROM_URL (always for photos, optional for videos) requires
     * the media host to be a domain verified for URL ownership in the TikTok
     * Developer Portal. R2's S3 endpoint — and the presigned URLs built from it —
     * live on Cloudflare's shared `*.r2.cloudflarestorage.com` domain, which we
     * cannot verify. So we expose media through this time-limited *signed* route
     * on our own API domain instead. The signature makes the link tamper-proof
     * and short-lived even though it carries no session auth (TikTok pulls it
     * server-side with no cookies).
     *
     * TikTok doesn't follow redirects, so the bytes are always streamed from here.
     */
    public function raw(Request $request, PostMedia $media): StreamedResponse
    {
        abort_unless($request->hasValidSignature(), 403, 'Invalid or expired media link.');

        $path = $media->path;

        abort_if(! $path || str_starts_with($path, 'http'), 404, 'Media is not stored on our disks.');

        // Same lookup order as the publishers: public disk first, then R2.
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            $disk = Storage::disk('r2');
            abort_unless($disk->exists($path), 404, 'Media object not found.');
        }

        // Open the file before answering, so a storage error is a clean 502
        // instead of a 200 with a missing body.
        $size = $disk->size($path);
        $stream = $disk->readStream($path);

        abort_unless(is_resource($stream), 502, 'Media object could not be read.');

        return new StreamedResponse(function () use ($stream) {
            // A large video can outlast PHP's default execution time.
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }

            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $this->mimeForPath($path),
            'Content-Length' => (string) $size,
            'Accept-Ranges' => 'none',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Best-effort content type from the stored object's extension. TikTok pulls
     * JPEG/WEBP/PNG photos and MP4/MOV/WEBM videos.
     */
    private function mimeForPath(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            default => 'application/octet-stream',
        };
    }
}
