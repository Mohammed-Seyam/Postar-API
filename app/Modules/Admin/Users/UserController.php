<?php

namespace App\Modules\Admin\Users;

use App\Models\Post;
use App\Models\SubscriptionAdjustment;
use App\Models\User;
use App\Models\UserRestriction;
use App\Modules\Admin\Audit\AdminAuditLog;
use App\Modules\Admin\Authentication\StepUpVerifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer accounts. Every response lists its columns explicitly, so passwords
 * and provider tokens cannot appear by accident.
 */
class UserController
{
    private const BILLABLE = ['active', 'trialing', 'past_due', 'paused'];

    public function __construct(private RestrictionService $restrictions, private StepUpVerifier $stepUp) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,suspended,banned',
            'plan' => 'nullable|integer',
            'registered_from' => 'nullable|date_format:Y-m-d',
            'registered_to' => 'nullable|date_format:Y-m-d',
            'activity' => 'nullable|in:active_7,active_30,inactive_30',
            'sort' => 'nullable|in:name,email,created_at,last_active_at',
            'direction' => 'nullable|in:asc,desc',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $full = $request->user()->hasPermission('users.view');
        $sort = $filters['sort'] ?? ($full ? 'created_at' : 'name');
        // Roles that only see basic details may not probe the rest through filters.
        abort_if(
            ! $full && (array_intersect(['status', 'registered_from', 'registered_to', 'activity'], array_keys(array_filter($filters)))
                || in_array($sort, ['created_at', 'last_active_at'], true)),
            403, 'Your role cannot filter by those fields.'
        );

        $query = User::query()->with(['plan:id,display_name', 'restrictions' => fn ($q) => $q->active()]);

        if ($search = trim($filters['search'] ?? '')) {
            $query->where(fn (Builder $q) => $q
                ->whereRaw("name LIKE ? ESCAPE '!'", [$this->likeValue($search)])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$this->likeValue($search)])
                ->orWhere('id', $search));
        }

        match ($filters['status'] ?? null) {
            'active' => $query->whereDoesntHave('restrictions', fn ($q) => $q->active()),
            'banned' => $query->whereHas('restrictions', fn ($q) => $q->active()->where('type', UserRestriction::BAN)),
            'suspended' => $query->whereHas('restrictions', fn ($q) => $q->active()->where('type', UserRestriction::SUSPENSION)),
            default => null,
        };

        match ($filters['activity'] ?? null) {
            'active_7' => $query->where('last_active_at', '>=', now()->subDays(7)),
            'active_30' => $query->where('last_active_at', '>=', now()->subDays(30)),
            'inactive_30' => $query->where(fn ($q) => $q->whereNull('last_active_at')->orWhere('last_active_at', '<', now()->subDays(30))),
            default => null,
        };

        $query->when($filters['plan'] ?? null, fn ($q, $plan) => $q->where('plan_id', $plan))
            ->when($filters['registered_from'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($filters['registered_to'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '<=', $date))
            ->orderBy($sort, $filters['direction'] ?? ($sort === 'name' || $sort === 'email' ? 'asc' : 'desc'))
            ->orderBy('id');

        $page = $query->paginate($filters['per_page'] ?? 25);
        $page->through(fn (User $user) => $this->summary($user, $full));

        return response()->json($page);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        $admin = $request->user();
        $full = $admin->hasPermission('users.view');
        $user->load(['plan:id,display_name', 'restrictions' => fn ($q) => $q->active()]);
        $data = $this->summary($user, $full);

        if ($full) {
            $current = $user->restrictions->sortByDesc(fn ($r) => $r->type === UserRestriction::BAN)->first();
            $data['restriction'] = $current?->only(['type', 'reason', 'starts_at', 'expires_at']);
            $data['has_billable_subscription'] = DB::table('subscriptions')
                ->where('user_id', $user->id)->whereIn('status', self::BILLABLE)->exists();
            $data['complimentary_until'] = SubscriptionAdjustment::inForce()
                ->where('user_id', $user->id)->max('ends_at');
            $data['overdue_posts'] = $user->posts()->where('status', 'scheduled')->where('scheduled_at', '<=', now())->count();
        }

        return response()->json($data);
    }

    public function subscriptions(User $user): JsonResponse
    {
        return response()->json(['data' => DB::table('subscriptions')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->get(['paddle_subscription_id', 'status', 'paddle_plan_id', 'current_period_end',
                'cancel_at_period_end', 'cancel_at', 'ends_at', 'created_at'])]);
    }

    public function payments(User $user): JsonResponse
    {
        return response()->json(DB::table('transactions')
            ->where('billable_id', $user->id)
            ->where('billable_type', User::class)
            ->orderByDesc('billed_at')->orderByDesc('id')
            ->paginate(25, ['paddle_id', 'invoice_number', 'status', 'total', 'tax', 'currency', 'billed_at']));
    }

    public function publishing(User $user): JsonResponse
    {
        $accounts = $user->socialAccounts()->withTrashed()->get()->map(fn ($account) => $account->only(
            ['id', 'platform', 'account_name', 'username', 'is_active', 'token_expires_at', 'created_at', 'deleted_at']
        ));

        $posts = Post::withTrashed()->where('user_id', $user->id)
            ->with(['targets.socialAccount' => fn ($q) => $q->withTrashed()])
            ->orderByDesc('created_at')
            ->paginate(20)
            ->through(fn (Post $post) => [
                'id' => $post->id,
                'title' => $post->title,
                'status' => $post->status,
                'scheduled_at' => $post->scheduled_at,
                'created_at' => $post->created_at,
                'deleted' => $post->trashed(),
                'targets' => $post->targets->map(fn ($target) => [
                    'platform' => $target->socialAccount?->platform,
                    'status' => $target->status,
                    'error_message' => $this->scrub($target->error_message),
                    'published_at' => $target->published_at,
                ]),
            ]);

        return response()->json(['accounts' => $accounts, 'posts' => $posts]);
    }

    public function activity(User $user): JsonResponse
    {
        $history = $user->restrictions()->with(['admin:id,name', 'revokedBy:id,name'])->orderByDesc('id')->get()
            ->map(fn (UserRestriction $r) => $r->only(['id', 'type', 'reason', 'starts_at', 'expires_at', 'revoked_at', 'revoke_reason'])
                + ['admin' => $r->admin?->name, 'revoked_by' => $r->revokedBy?->name]);

        return response()->json([
            'restrictions' => $history,
            'admin_actions' => AdminAuditLog::with('admin:id,name')
                ->where('target_type', 'User')->where('target_id', $user->id)
                ->orderByDesc('id')->limit(100)->get(['id', 'admin_id', 'action', 'reason', 'created_at']),
            'active_days' => DB::table('user_activity_days')->where('user_id', $user->id)
                ->orderByDesc('date')->limit(30)->pluck('date'),
        ]);
    }

    public function suspend(Request $request, User $user): JsonResponse
    {
        $data = $this->confirmed($request, ['expires_at' => 'nullable|date|after:now']);

        $this->restrictions->restrict(
            $user, $request->user(), UserRestriction::SUSPENSION, $data['reason'],
            isset($data['expires_at']) ? Carbon::parse($data['expires_at'])->utc() : null,
        );

        return $this->show($request, $user);
    }

    public function ban(Request $request, User $user): JsonResponse
    {
        $data = $this->confirmed($request);
        $this->restrictions->restrict($user, $request->user(), UserRestriction::BAN, $data['reason']);

        return $this->show($request, $user);
    }

    public function reactivate(Request $request, User $user): JsonResponse
    {
        $data = $this->confirmed($request);
        $this->restrictions->lift($user, $request->user(), UserRestriction::SUSPENSION, $data['reason']);

        return $this->show($request, $user);
    }

    public function unban(Request $request, User $user): JsonResponse
    {
        $data = $this->confirmed($request);
        $this->restrictions->lift($user, $request->user(), UserRestriction::BAN, $data['reason']);

        return $this->show($request, $user);
    }

    /** Every account action needs a reason and a fresh authenticator code. */
    private function confirmed(Request $request, array $rules = []): array
    {
        $data = $request->validate($rules + ['reason' => 'required|string|min:5|max:1000', 'code' => 'required|digits:6']);
        $this->stepUp->verify($request->user(), $data['code']);

        return $data;
    }

    private function summary(User $user, bool $full): array
    {
        $data = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'plan' => $user->plan?->display_name,
        ];

        return $full ? $data + [
            'status' => $user->accountStatus(),
            'created_at' => $user->created_at,
            'last_login_at' => $user->last_login_at,
            'last_active_at' => $user->last_active_at,
        ] : $data;
    }

    private function likeValue(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
    }

    /** Provider errors can quote the request URL, token included. */
    private function scrub(?string $message): ?string
    {
        return $message === null ? null : preg_replace(
            ['/((?:access_token|refresh_token|client_secret|code)=)[^&\s"\']+/i', '/(Bearer\s+)[A-Za-z0-9._\-]+/'],
            '$1[redacted]',
            $message,
        );
    }
}
