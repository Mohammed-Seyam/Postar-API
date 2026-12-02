<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/**
 * Raised by TargetAccountResolver when the requested targets can't be mapped
 * to the user's connected accounts. Rendered as a 422 by the controller.
 */
class TargetResolutionException extends \Exception
{
    public function __construct(private readonly array $payload)
    {
        parent::__construct($payload['error'] ?? 'target_resolution_failed');
    }

    public function toResponse(): JsonResponse
    {
        return response()->json($this->payload, 422);
    }

    /** Legacy platforms[] request names a platform with no active account. */
    public static function missingPlatforms(array $platforms): self
    {
        return new self([
            'error' => 'Some platforms are not connected to your account.',
            'missing' => array_values($platforms),
        ]);
    }

    /** Legacy platforms[] request names a platform that has several accounts. */
    public static function ambiguousPlatforms(array $platforms): self
    {
        return new self([
            'error' => 'ambiguous_platform',
            'message' => 'You have more than one account on these platforms. Choose the accounts to post to.',
            'platforms' => array_values($platforms),
        ]);
    }
}
