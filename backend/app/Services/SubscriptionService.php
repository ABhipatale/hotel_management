<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubscriptionService
{
    /** Subscription granted by the platform admin when a company is created (no payment record). */
    public function grant(Company $company, SubscriptionPlan $plan, string $cycle = 'monthly', ?array $offline = null): Subscription
    {
        $start = now();

        $sub = Subscription::create([
            'company_id' => $company->id,
            'plan_id' => $plan->id,
            'billing_cycle' => $cycle,
            'status' => 'active',
            'starts_at' => $start,
            'ends_at' => $cycle === 'yearly' ? $start->copy()->addYear() : $start->copy()->addMonth(),
        ]);

        if ($offline) {
            $this->recordOffline($company, $sub, $cycle, $offline);
        }

        return $sub;
    }

    /** Money the super admin collected outside the gateway (cash, UPI, bank transfer, cheque). */
    public function recordOffline(Company $company, Subscription $sub, string $cycle, array $offline): SubscriptionPayment
    {
        return SubscriptionPayment::create([
            'company_id' => $company->id,
            'subscription_id' => $sub->id,
            'invoice_no' => 'INV-'.\App\Support\BizTime::now()->format('Ymd').'-'.strtoupper(Str::random(6)),
            'amount' => $offline['amount'],
            'billing_cycle' => $cycle,
            'mode' => 'offline',
            'method' => $offline['method'] ?? null,
            'note' => $offline['note'] ?? null,
            'gateway' => 'offline',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
    }

    /** Activate / renew / upgrade / downgrade: closes the old subscription and opens a new one. */
    public function activate(
        Company $company,
        SubscriptionPlan $plan,
        string $cycle,
        ?string $gateway = null,
        ?string $gatewayRef = null,
        ?SubscriptionPayment $pending = null,
        ?array $offline = null,
        ?string $gatewayPaymentId = null,
    ): Subscription {
        return DB::transaction(function () use ($company, $plan, $cycle, $gateway, $gatewayRef, $pending, $offline, $gatewayPaymentId) {
            // Lock the company row so two simultaneous activations stack their periods instead of overwriting.
            $company = Company::withTrashed()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            if ($pending) {
                // Idempotent: lock the pending row; if already paid/refunded return its subscription
                $pending = SubscriptionPayment::whereKey($pending->id)->lockForUpdate()->firstOrFail();
                if (in_array($pending->status, ['paid', 'refunded'], true) && $pending->subscription_id) {
                    if ($gatewayPaymentId && ! $pending->gateway_payment_id) {
                        $pending->forceFill(['gateway_payment_id' => $gatewayPaymentId])->save();
                    }

                    return Subscription::findOrFail($pending->subscription_id)->load('plan');
                }
            }

            $current = $this->current($company);
            // Renewal of the same plan extends from the later of now / current end.
            $start = ($current && $current->plan_id === $plan->id && $current->ends_at->isFuture()) ? $current->ends_at : now();
            $end = $cycle === 'yearly' ? $start->copy()->addYear() : $start->copy()->addMonth();

            if ($current) {
                $current->update(['status' => 'expired', 'ends_at' => min($current->ends_at, now())]);
            }

            $sub = Subscription::create([
                'company_id' => $company->id,
                'plan_id' => $plan->id,
                'billing_cycle' => $cycle,
                'status' => 'active',
                'starts_at' => $start,
                'ends_at' => $end,
            ]);

            if ($pending) {
                $pending->forceFill([
                    'subscription_id' => $sub->id,
                    'gateway' => $gateway,
                    'gateway_payment_id' => $gatewayPaymentId ?: $pending->gateway_payment_id,
                    'status' => 'paid',
                    'paid_at' => $pending->paid_at ?? now(),
                    'review_note' => null,
                ])->save();
            } else {
                SubscriptionPayment::create([
                    'company_id' => $company->id,
                    'subscription_id' => $sub->id,
                    'invoice_no' => 'INV-'.\App\Support\BizTime::now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                    'amount' => $offline['amount'] ?? $company->priceFor($plan, $cycle),
                    'billing_cycle' => $cycle,
                    'mode' => $offline ? 'offline' : 'online',
                    'method' => $offline['method'] ?? null,
                    'note' => $offline['note'] ?? null,
                    'gateway' => $offline ? 'offline' : $gateway,
                    'gateway_ref' => $gatewayRef,
                    'gateway_payment_id' => $gatewayPaymentId,
                    'status' => 'paid',
                    'paid_at' => now(),
                ]);
            }

            if ($company->status !== 'suspended') {
                $company->forceFill(['status' => 'active'])->save();
            }

            return $sub->load('plan');
        });
    }

    /**
     * Single gate for settling a Razorpay payment (called from confirm, webhook, and check).
     * Verifies order, currency, and amount, captures authorized payments, and activates idempotently.
     *
     * @return array{result: string, subscription: ?Subscription, note: ?string}
     */
    public function settle(SubscriptionPayment $payment, array $rzPayment, PaymentGateway $gw, string $source = 'razorpay'): array
    {
        $payment->refresh();

        $rzPaymentId = (string) ($rzPayment['id'] ?? '');
        $rzOrderId = (string) ($rzPayment['order_id'] ?? '');
        $currency = strtoupper((string) ($rzPayment['currency'] ?? 'INR'));
        $paidPaise = (int) ($rzPayment['amount'] ?? 0);
        $status = strtolower((string) ($rzPayment['status'] ?? ''));

        if ($payment->status === 'refunded') {
            return [
                'result' => 'repeat',
                'subscription' => $payment->subscription_id ? Subscription::find($payment->subscription_id)?->load('plan') : null,
                'note' => 'Already refunded',
            ];
        }

        if ($payment->status === 'paid' && $payment->subscription_id && ! $payment->review_note) {
            if ($rzPaymentId !== '' && ! $payment->gateway_payment_id) {
                $payment->forceFill(['gateway_payment_id' => $rzPaymentId])->save();
            }

            return [
                'result' => 'repeat',
                'subscription' => Subscription::find($payment->subscription_id)?->load('plan'),
                'note' => null,
            ];
        }

        $company = Company::find($payment->company_id);
        if (! $company) {
            $payment->forceFill([
                'gateway_payment_id' => $rzPaymentId ?: $payment->gateway_payment_id,
                'review_note' => 'Company deleted',
            ])->save();

            return ['result' => 'needs_review', 'subscription' => null, 'note' => 'Company deleted'];
        }

        if ($rzOrderId === '' || $rzOrderId !== (string) $payment->gateway_ref) {
            $payment->forceFill(['review_note' => 'Order mismatch'])->save();

            return ['result' => 'needs_review', 'subscription' => null, 'note' => 'Order mismatch'];
        }

        if ($currency !== 'INR') {
            $payment->forceFill([
                'gateway_payment_id' => $rzPaymentId ?: $payment->gateway_payment_id,
                'review_note' => "Currency mismatch: {$currency}",
            ])->save();

            return ['result' => 'needs_review', 'subscription' => null, 'note' => "Currency mismatch: {$currency}"];
        }

        $expectedPaise = (int) round(((float) $payment->amount) * 100);
        if ($paidPaise !== $expectedPaise || $paidPaise <= 0) {
            $note = "Amount mismatch ({$paidPaise} != {$expectedPaise})";
            $payment->forceFill([
                'gateway_payment_id' => $rzPaymentId ?: $payment->gateway_payment_id,
                'review_note' => $note,
            ])->save();

            return ['result' => 'needs_review', 'subscription' => null, 'note' => $note];
        }

        if ($status === 'authorized') {
            if ($rzPaymentId === '') {
                return ['result' => 'ignored', 'subscription' => null, 'note' => 'Authorized without payment id'];
            }
            try {
                $captured = $gw->capturePayment($rzPaymentId, $expectedPaise);
            } catch (\Throwable $e) {
                report($e);
                $payment->forceFill([
                    'gateway_payment_id' => $rzPaymentId,
                    'review_note' => 'Capture failed',
                ])->save();

                return ['result' => 'needs_review', 'subscription' => null, 'note' => 'Capture failed'];
            }
            $status = strtolower((string) ($captured['status'] ?? ''));
            $capturedAmount = (int) ($captured['amount'] ?? $paidPaise);
            if ($status !== 'captured' || $capturedAmount !== $expectedPaise) {
                $note = "Capture returned {$status}";
                $payment->forceFill([
                    'gateway_payment_id' => $rzPaymentId,
                    'review_note' => $note,
                ])->save();

                return ['result' => 'needs_review', 'subscription' => null, 'note' => $note];
            }
        }

        if ($status !== 'captured') {
            return ['result' => 'ignored', 'subscription' => null, 'note' => "Payment status: {$status}"];
        }

        // If it was already activated on signature fallback and needed verification, clear review_note now
        if ($payment->status === 'paid' && $payment->subscription_id) {
            $payment->forceFill([
                'gateway_payment_id' => $rzPaymentId ?: $payment->gateway_payment_id,
                'review_note' => null,
            ])->save();

            return [
                'result' => 'repeat',
                'subscription' => Subscription::find($payment->subscription_id)?->load('plan'),
                'note' => null,
            ];
        }

        $sub = $this->activate(
            $company,
            SubscriptionPlan::current(),
            (string) $payment->billing_cycle,
            'razorpay',
            $payment->gateway_ref,
            $payment,
            null,
            $rzPaymentId ?: null,
        );

        if ($sub->wasRecentlyCreated) {
            AuditLog::create([
                'company_id' => $company->id,
                'user_id' => auth()->id(),
                'action' => 'subscription.change',
                'entity' => 'subscription',
                'entity_id' => $sub->id,
                'meta' => [
                    'cycle' => $payment->billing_cycle,
                    'source' => $source,
                    'payment_id' => $rzPaymentId ?: null,
                ],
                'ip' => request()?->ip(),
            ]);

            return ['result' => 'activated', 'subscription' => $sub, 'note' => null];
        }

        return ['result' => 'repeat', 'subscription' => $sub, 'note' => null];
    }

    /** Records a full or partial refund from Razorpay without automatically ending the subscription. */
    public function recordRefund(SubscriptionPayment $payment, int $totalRefundedPaise, ?string $refundId = null, ?string $paymentId = null): void
    {
        DB::transaction(function () use ($payment, $totalRefundedPaise, $refundId, $paymentId) {
            $p = SubscriptionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $oldRefunded = (float) $p->refunded_amount;
            $oldStatus = $p->status;

            $refundedRupees = min((float) $p->amount, round(max(0, $totalRefundedPaise) / 100, 2));
            $refundedRupees = max($oldRefunded, $refundedRupees);
            $isFull = (float) $p->amount > 0 && $refundedRupees >= (float) $p->amount;

            $p->forceFill([
                'gateway_payment_id' => $paymentId ?: $p->gateway_payment_id,
                'refunded_amount' => $refundedRupees,
                'status' => $isFull ? 'refunded' : $p->status,
            ])->save();

            if ($refundedRupees > $oldRefunded || ($isFull && $oldStatus !== 'refunded')) {
                AuditLog::create([
                    'company_id' => $p->company_id,
                    'user_id' => auth()->id(),
                    'action' => 'subscription.refund',
                    'entity' => 'subscription_payment',
                    'entity_id' => $p->id,
                    'meta' => [
                        'refund_id' => $refundId,
                        'refunded_amount' => $refundedRupees,
                        'full' => $isFull,
                    ],
                    'ip' => request()?->ip(),
                ]);
            }
        });
    }

    /**
     * Queries Razorpay for payments on a specific order and settles if captured/authorized.
     *
     * @return array{activated: bool, subscription: ?Subscription, note: ?string}
     */
    public function checkPayment(SubscriptionPayment $payment, PaymentGateway $gw, bool $force = false, string $source = 'check'): array
    {
        if ($payment->gateway !== 'razorpay' || ! $payment->gateway_ref || ! $gw->configured()) {
            return ['activated' => false, 'subscription' => null, 'note' => null];
        }

        if (! $force && $payment->checked_at && $payment->checked_at->gt(now()->subSeconds(15))) {
            return ['activated' => false, 'subscription' => null, 'note' => null];
        }

        $payment->forceFill(['checked_at' => now()])->save();

        try {
            $items = $gw->fetchOrderPayments($payment->gateway_ref);
        } catch (\Throwable $e) {
            report($e);

            return ['activated' => false, 'subscription' => null, 'note' => 'Could not reach Razorpay.'];
        }

        $byStatus = fn (string $s) => collect($items)->first(fn ($x) => strtolower((string) ($x['status'] ?? '')) === $s);
        $candidate = $byStatus('captured') ?? $byStatus('authorized') ?? $byStatus('refunded');

        if (! $candidate) {
            return ['activated' => false, 'subscription' => null, 'note' => 'No completed payment found on Razorpay yet.'];
        }

        if ($payment->status === 'paid' && ! $payment->review_note) {
            $amtRefunded = (int) ($candidate['amount_refunded'] ?? 0);
            if ($amtRefunded > 0) {
                $this->recordRefund($payment, $amtRefunded, null, $candidate['id'] ?? null);

                return ['activated' => false, 'subscription' => null, 'note' => 'Refund synced from Razorpay.'];
            }

            return ['activated' => false, 'subscription' => null, 'note' => 'Payment verified.'];
        }

        $res = $this->settle($payment, $candidate, $gw, $source);
        $amtRefunded = (int) ($candidate['amount_refunded'] ?? 0);
        if ($amtRefunded > 0) {
            $this->recordRefund($payment->fresh(), $amtRefunded, null, $candidate['id'] ?? null);
        }

        return [
            'activated' => $res['result'] === 'activated',
            'subscription' => $res['subscription'],
            'note' => $res['note'],
        ];
    }

    /** Checks recent pending/failed/unverified Razorpay payments for a company. */
    public function checkRecentPending(Company $company, PaymentGateway $gw, bool $force = false, string $source = 'check'): ?Subscription
    {
        if (! $gw->configured()) {
            return null;
        }

        $rows = SubscriptionPayment::where('company_id', $company->id)
            ->where('gateway', 'razorpay')
            ->whereNotNull('gateway_ref')
            ->where('created_at', '>=', now()->subDays(7))
            ->where(function ($q) {
                $q->whereIn('status', ['pending', 'failed'])
                    ->orWhereNotNull('review_note');
            })
            ->latest('id')
            ->limit(5)
            ->get();

        $activatedSub = null;
        foreach ($rows as $row) {
            $res = $this->checkPayment($row, $gw, $force, $source);
            if ($res['activated'] && $res['subscription']) {
                $activatedSub = $res['subscription'];
            }
        }

        return $activatedSub;
    }

    public function current(Company $company): ?Subscription
    {
        return Subscription::where('company_id', $company->id)->latest('ends_at')->latest('id')->first();
    }

    public function state(Company $company): array
    {
        $sub = $this->current($company)?->load('plan');

        return [
            'subscription' => $sub,
            'expired' => ! $sub || $sub->isExpired(),
            // never had a subscription: the customer must purchase one on first login
            'pending' => ! $sub,
            'plan' => $sub?->plan,
        ];
    }
}
