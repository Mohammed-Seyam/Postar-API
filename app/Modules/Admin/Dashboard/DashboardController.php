<?php

namespace App\Modules\Admin\Dashboard;

use App\Models\SubscriptionAdjustment;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Platform overview. Each number's rule is in DEFINITIONS, which is sent with
 * the data so the screen shows the same wording. Days are UTC. Revenue and
 * payment figures wait for Phase 3.
 */
class DashboardController
{
    private const DEFINITIONS = [
        'total_users' => 'Accounts that exist now.',
        'new_users' => 'Accounts created in the period.',
        'active_users' => 'Users who registered, signed in or created a post in the period. Background requests do not count.',
        'active_subscriptions' => 'Users with a Paddle subscription that is active, trialing or past due, now.',
        'paid_subscriptions' => 'Users with a Paddle subscription that is active or past due, now. Trials are excluded.',
        'published' => 'Uploads to a social account that succeeded in the period.',
        'failed' => 'Uploads to a social account that are failed now and last changed in the period.',
        'success_rate' => 'Published divided by published plus failed.',
        'complimentary' => 'Users with a complimentary plan in force now. Never counted as revenue.',
        'revenue' => 'Total of completed or paid transactions billed in the period, per currency, including tax and before refunds.',
    ];

    public function overview(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request);

        $registrations = $this->daily(DB::table('users'), 'created_at', 'COUNT(*)', $from, $to);
        $active = $this->daily(DB::table('user_activity_days'), 'date', 'COUNT(DISTINCT user_id)', $from, $to);
        $published = $this->daily(DB::table('post_targets')->where('status', 'published'), 'published_at', 'COUNT(*)', $from, $to);
        $failed = $this->daily(DB::table('post_targets')->where('status', 'failed'), 'updated_at', 'COUNT(*)', $from, $to);

        $totalPublished = array_sum($published);
        $totalFailed = array_sum($failed);

        $days = [];
        foreach (CarbonPeriod::create($from, '1 day', $to) as $day) {
            $date = $day->toDateString();
            $days[] = [
                'date' => $date,
                'new_users' => $registrations[$date] ?? 0,
                'active_users' => $active[$date] ?? 0,
                'published' => $published[$date] ?? 0,
                'failed' => $failed[$date] ?? 0,
            ];
        }

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'cards' => [
                'total_users' => DB::table('users')->count(),
                'new_users' => array_sum($registrations),
                'active_users' => DB::table('user_activity_days')
                    ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                    ->distinct()->count('user_id'),
                'active_subscriptions' => $this->subscribers(['active', 'trialing', 'past_due']),
                'paid_subscriptions' => $this->subscribers(['active', 'past_due']),
                'published' => $totalPublished,
                'failed' => $totalFailed,
                'complimentary' => SubscriptionAdjustment::inForce()->distinct()->count('user_id'),
                'success_rate' => $totalPublished + $totalFailed === 0
                    ? null
                    : round($totalPublished * 100 / ($totalPublished + $totalFailed), 1),
            ],
            'plans' => DB::table('plans')
                ->leftJoin('users', 'users.plan_id', '=', 'plans.id')
                ->groupBy('plans.id', 'plans.display_name')
                ->orderBy('plans.id')
                ->get(['plans.display_name as name', DB::raw('COUNT(users.id) as users')]),
            'revenue' => $request->user()->hasPermission('dashboard.revenue') ? $this->revenue($from, $to) : null,
            'days' => $days,
            'definitions' => self::DEFINITIONS,
        ]);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'range' => 'nullable|in:today,7d,30d,90d,custom',
            'from' => 'required_if:range,custom|date_format:Y-m-d',
            'to' => 'required_if:range,custom|date_format:Y-m-d|after_or_equal:from',
        ]);
        $range = $data['range'] ?? '30d';
        $today = CarbonImmutable::now('UTC')->startOfDay();

        if ($range === 'custom') {
            $from = CarbonImmutable::parse($data['from'], 'UTC')->startOfDay();
            $to = CarbonImmutable::parse($data['to'], 'UTC')->startOfDay();
            abort_if($from->diffInDays($to) > 365, 422, 'Choose a period of one year or less.');

            return [$from, $to];
        }

        $days = ['today' => 1, '7d' => 7, '30d' => 30, '90d' => 90][$range];

        return [$today->subDays($days - 1), $today];
    }

    /** @return array<string, int> date => count */
    private function daily(Builder $query, string $column, string $count, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $query
            ->where($column, '>=', $column === 'date' ? $from->toDateString() : $from)
            ->where($column, '<', $column === 'date' ? $to->addDay()->toDateString() : $to->addDay())
            ->selectRaw("DATE({$column}) as day, {$count} as total")
            ->groupByRaw("DATE({$column})")
            ->pluck('total', 'day')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /** @return array<string, string> currency => amount. Stored amounts are text. */
    private function revenue(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = [];

        DB::table('transactions')
            ->whereIn('status', ['completed', 'paid'])
            ->where('billed_at', '>=', $from)->where('billed_at', '<', $to->addDay())
            ->orderBy('id')
            ->each(function ($row) use (&$totals) {
                // Work in cents so the sum is exact.
                $totals[$row->currency] = ($totals[$row->currency] ?? 0)
                    + (int) round((float) str_replace(',', '', $row->total) * 100);
            });

        return array_map(fn (int $cents) => number_format($cents / 100, 2, '.', ''), $totals);
    }

    private function subscribers(array $statuses): int
    {
        return DB::table('subscriptions')->whereIn('status', $statuses)->distinct()->count('user_id');
    }
}
