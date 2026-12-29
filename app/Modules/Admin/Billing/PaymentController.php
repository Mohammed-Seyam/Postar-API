<?php

namespace App\Modules\Admin\Billing;

use App\Modules\Admin\Authentication\StepUpVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Payments as recorded from Paddle. Read-only; reconciliation is the one action. */
class PaymentController
{
    private const COLUMNS = ['transactions.id', 'transactions.paddle_id', 'transactions.paddle_subscription_id',
        'transactions.invoice_number', 'transactions.status', 'transactions.total', 'transactions.tax',
        'transactions.currency', 'transactions.billed_at', 'transactions.created_at',
        'users.id as user_id', 'users.name as user_name', 'users.email as user_email'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => 'nullable|string|max:30',
            'search' => 'nullable|string|max:100',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'page' => 'nullable|integer|min:1',
        ]);
        $like = isset($filters['search']) ? '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']).'%' : null;

        return response()->json($this->query()
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('transactions.status', $status))
            ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('billed_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('billed_at', '<=', $date))
            ->when($like, fn ($q) => $q->where(fn ($q) => $q
                ->whereRaw("users.email LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("transactions.paddle_id LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("transactions.invoice_number LIKE ? ESCAPE '!'", [$like])))
            ->orderByDesc('billed_at')->orderByDesc('transactions.id')
            ->paginate(25, self::COLUMNS));
    }

    public function show(int $payment): JsonResponse
    {
        $row = $this->query()->where('transactions.id', $payment)->first(self::COLUMNS);
        abort_unless((bool) $row, 404, 'No such payment.');

        return response()->json([
            'payment' => $row,
            'subscription' => DB::table('subscriptions')->where('paddle_subscription_id', $row->paddle_subscription_id)
                ->whereNotNull('paddle_subscription_id')->first(['id', 'status', 'current_period_end']),
            'events' => DB::table('webhook_logs')->where('payload->data->id', $row->paddle_id)
                ->orderByDesc('id')->limit(50)->get(['event_type', 'received_at', 'processed_at']),
            'reconciliations' => $this->history($row->paddle_id),
        ]);
    }

    /** Recent attempts, including those for payments that were never recorded here. */
    public function reconciliations(): JsonResponse
    {
        return response()->json(['data' => $this->history(null)]);
    }

    /** Takes Paddle's transaction id, because the payment may be missing here. */
    public function reconcile(Request $request, ReconciliationService $reconciliation, StepUpVerifier $stepUp): JsonResponse
    {
        $data = $request->validate([
            'transaction_id' => ['required', 'string', 'max:100', 'regex:/^txn_[A-Za-z0-9]+$/'],
            'reason' => 'required|string|min:5|max:1000',
            'code' => 'required|digits:6',
        ]);
        $stepUp->verify($request->user(), $data['code']);

        return response()->json($reconciliation->reconcile($data['transaction_id'], $request->user(), $data['reason']));
    }

    private function query()
    {
        return DB::table('transactions')->leftJoin('users', 'users.id', '=', 'transactions.billable_id');
    }

    private function history(?string $transactionId)
    {
        return DB::table('payment_reconciliations')
            ->join('admins', 'admins.id', '=', 'payment_reconciliations.admin_id')
            ->when($transactionId, fn ($q) => $q->where('paddle_transaction_id', $transactionId))
            ->orderByDesc('payment_reconciliations.id')->limit(50)
            ->get(['payment_reconciliations.id', 'paddle_transaction_id', 'outcome', 'detail', 'reason',
                'admins.name as admin', 'payment_reconciliations.created_at']);
    }
}
