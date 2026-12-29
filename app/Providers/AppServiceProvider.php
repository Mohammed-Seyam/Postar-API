<?php

namespace App\Providers;

use App\Listeners\PaddleEventListener;
use App\Modules\Admin\Authorization\Permissions;
use App\Modules\Admin\Models\Admin;
use App\Models\Post;
use App\Models\User;
use App\Services\UserActivity;
use Laravel\Sanctum\Sanctum;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Paddle\Events\SubscriptionCanceled;
use Laravel\Paddle\Events\SubscriptionCreated;
use Laravel\Paddle\Events\SubscriptionUpdated;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // One gate per Control Center permission, used as can:<permission>.
        foreach (array_keys(Permissions::MATRIX) as $permission) {
            Gate::define($permission, fn ($actor) => $actor instanceof Admin && $actor->hasPermission($permission));
        }

        // Suspended and banned accounts are refused even if a token survives.
        Sanctum::authenticateAccessTokensUsing(fn ($token, bool $isValid) => $isValid
            && ! ($token->tokenable instanceof User && $token->tokenable->isRestricted()));

        Post::created(function (Post $post) {
            if ($post->user) {
                UserActivity::record($post->user);
            }
        });

        Event::listen(SubscriptionCreated::class, [PaddleEventListener::class, 'handle']);
        Event::listen(SubscriptionUpdated::class, [PaddleEventListener::class, 'handle']);
        Event::listen(SubscriptionCanceled::class, [PaddleEventListener::class, 'handle']);

        \Laravel\Paddle\Cashier::useSubscriptionModel(\App\Models\Subscription::class);
    }
}
