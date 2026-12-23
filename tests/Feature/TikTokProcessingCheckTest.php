<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\SocialAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TikTokProcessingCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_targets_the_publish_job_has_let_go_of_are_checked(): void
    {
        Http::preventStrayRequests();
        Mail::fake();
        Http::fake(['https://open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response([
            'data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => ['1']],
            'error' => ['code' => 'ok'],
        ])]);

        $account = SocialAccount::factory()->create(['platform' => 'tiktok', 'access_token' => 't', 'token_expires_at' => now()->addDay()]);
        $post = Post::factory()->create(['user_id' => $account->user_id, 'status' => 'publishing', 'thumbnail_path' => null]);
        $target = $post->targets()->create(['social_account_id' => $account->id, 'status' => 'processing', 'platform_post_id' => 'pub_1']);

        $this->artisan('postar:check-processing-posts')->assertSuccessful();
        $this->assertSame('processing', $target->fresh()->status);

        $this->travel(3)->minutes();
        $this->artisan('postar:check-processing-posts')->assertSuccessful();
        $this->assertSame('published', $target->fresh()->status);
    }
}
