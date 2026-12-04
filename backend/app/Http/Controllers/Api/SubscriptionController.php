<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\HotelTable;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\PaymentGateway;
use App\Services\SubscriptionService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SubscriptionController extends Controller
{
    public function __construct(private SubscriptionService $subs)
    {
    }

    public function current(Request $r)
    {
        $state = $this->subs->state(Tenant::company());

        return $state + [
            'usage' => [
                'staff' => User::inTenant(Tenant::id())->count(),
                'tables' => HotelTable::whereNull('parent_id')->count(),
            ],
        ];
    }

    /** Prices for THIS company: its own price if the platform admin set one, otherwise the default. */
    public function pricing()
    {
        $p = Tenant::company()->prices(SubscriptionPlan::current());

        return ['price_monthly' => $p['price_monthly'], 'price_yearly' => $p['price_yearly']];
    }

    /** Owners see paid/refunded payments plus any pending checkout created in the last hour. */
    public function payments()
    {
        return SubscriptionPayment::where('company_id', Tenant::id())
            ->where(function ($q) {
                $q->whereIn('status', ['paid', 'refunded'])
                    ->orWhere(function ($p) {
                        $p->where('status', 'pending')
                            ->where('created_at', '>=', now()->subHour());
                    });
            })
            ->latest()
            ->get();
    }

    /**
     * Step 1 of buying / renewing: checks recent pending Razorpay orders first,
     * activates ₹0 plans without Razorpay, or reuses an open order (< 30 min) for the same cycle and amount.
     */
    public function checkout(Request $r, PaymentGateway $gw)
    {
        $d = $r->validate(['billing_cycle' => 'required|in:monthly,yearly']);
        $plan = SubscriptionPlan::current();
        $company = Tenant::company();
        $amount = round((float) $company->priceFor($plan, $d['billing_cycle']), 2);

        if ($amount <= 0) {
            $sub = $this->subs->activate($company, $plan, $d['billing_cycle'], 'free', 'free_'.Str::random(10));
            if ($sub->wasRecentlyCreated) {
                AuditLog::record('subscription.change', 'subscription', $sub->id, ['cycle' => $d['billing_cycle'], 'source' => 'free']);
            }

            return ['mode' => 'free', 'subscription' => $sub, 'amount' => 0.0];
        }

        abort_unless($gw->configured() || $gw->simulated(), 503, 'Online payment is not set up yet. Please contact support.');

        if ($gw->configured()) {
            if ($activated = $this->subs->checkRecentPending($company, $gw, force: true, source: 'checkout_check')) {
                return ['mode' => 'already_paid', 'subscription' => $activated];
            }
        }

        $gateway = $gw->configured() ? 'razorpay' : 'simulated';
        $payment = SubscriptionPayment::where('company_id', $company->id)
            ->where('gateway', $gateway)
            ->where('status', 'pending')
            ->where('billing_cycle', $d['billing_cycle'])
            ->where('amount', $amount)
            ->whereNotNull('gateway_ref')
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest('id')
            ->first();

        if (! $payment) {
            $payment = SubscriptionPayment::create([
                'company_id' => $company->id,
                'invoice_no' => 'INV-'.\App\Support\BizTime::now()->format('Ymd').'-'.strtoupper(Str::random(6)),
                'amount' => $amount,
                'billing_cycle' => $d['billing_cycle'],
                'gateway' => $gateway,
                'status' => 'pending',
            ]);

            if ($gw->simulated()) {
                $payment->update(['gateway_ref' => 'sim_'.Str::random(14)]);
            } else {
                try {
                    $payment->update(['gateway_ref' => $gw->createOrder($payment, $company)]);
                } catch (\Throwable $e) {
                    report($e);
                    $payment->update(['status' => 'failed']);
                    abort(502, 'Could not start the payment. Please try again.');
                }
            }
        }

        if ($gw->simulated()) {
            return ['mode' => 'simulated', 'order_id' => $payment->gateway_ref, 'amount' => (float) $payment->amount];
        }

        return [
            'mode' => 'razorpay',
            'key_id' => config('services.razorpay.key_id'),
            'order_id' => $payment->gateway_ref,
            'amount' => (float) $payment->amount,
            'amount_paise' => (int) round(((float) $payment->amount) * 100),
            'currency' => 'INR',
            'name' => $company->name,
            'description' => 'Premium - '.$d['billing_cycle'],
            'prefill' => ['name' => $r->user()->name, 'email' => $r->user()->email, 'contact' => $r->user()->phone],
        ];
    }

    /** Step 2: verify the checkout signature, fetch payment state from Razorpay (with signature fallback), and settle. */
    public function confirm(Request $r, PaymentGateway $gw)
    {
        $d = $r->validate([
            'order_id' => 'required|string|max:120',
            'razorpay_payment_id' => 'nullable|string|max:120',
            'razorpay_signature' => 'nullable|string|max:200',
        ]);
        $company = Tenant::company();
        $payment = SubscriptionPayment::where('company_id', $company->id)->where('gateway_ref', $d['order_id'])->firstOrFail();

        if ($payment->status === 'paid' && $payment->subscription_id) {
            if (! empty($d['razorpay_payment_id']) && ! $payment->gateway_payment_id) {
                $payment->forceFill(['gateway_payment_id' => $d['razorpay_payment_id']])->save();
            }

            return response()->json(Subscription::findOrFail($payment->subscription_id)->load('plan'), 201);
        }

        abort_if($payment->status === 'refunded', 422, 'This payment was refunded.');
        abort_unless(in_array($payment->status, ['pending', 'failed'], true), 422, 'This payment can no longer be completed.');

        if ($payment->gateway === 'simulated') {
            abort_unless($gw->simulated(), 422, 'Payment could not be verified.');
            $sub = $this->subs->activate($company, SubscriptionPlan::current(), (string) $payment->billing_cycle, 'simulated', $payment->gateway_ref, $payment);
            if ($sub->wasRecentlyCreated) {
                AuditLog::record('subscription.change', 'subscription', $sub->id, ['cycle' => $payment->billing_cycle]);
            }

            return response()->json($sub, 201);
        }

        $rzPayId = (string) ($d['razorpay_payment_id'] ?? '');
        $rzSig = (string) ($d['razorpay_signature'] ?? '');
        abort_unless($gw->verifySignature($d['order_id'], $rzPayId, $rzSig), 422, 'Payment could not be verified.');

        try {
            $rzPayment = $gw->fetchPayment($rzPayId);
        } catch (\Throwable $e) {
            // If Razorpay's API is unreachable, activate on the verified signature and flag for re-check.
            report($e);
            $sub = $this->subs->activate(
                $company,
                SubscriptionPlan::current(),
                (string) $payment->billing_cycle,
                'razorpay',
                $payment->gateway_ref,
                $payment,
                null,
                $rzPayId ?: null,
            );
            $payment->forceFill(['review_note' => 'Needs verification (Razorpay unreachable)'])->save();
            if ($sub->wasRecentlyCreated) {
                AuditLog::record('subscription.change', 'subscription', $sub->id, [
                    'cycle' => $payment->billing_cycle,
                    'source' => 'confirm_fallback',
                    'payment_id' => $rzPayId,
                ]);
            }

            return response()->json($sub, 201);
        }

        $res = $this->subs->settle($payment, $rzPayment, $gw, 'confirm');
        if ($res['subscription']) {
            return response()->json($res['subscription'], 201);
        }

        abort(422, 'Payment could not be confirmed yet. Please check again in a moment.');
    }

    /** Self-repair endpoint: checks Razorpay for pending payments of this company and activates if captured. */
    public function check(Request $r, PaymentGateway $gw)
    {
        $d = $r->validate(['order_id' => 'nullable|string|max:120']);
        $company = Tenant::company();
        $activatedSub = null;

        if (! empty($d['order_id'])) {
            $payment = SubscriptionPayment::where('company_id', $company->id)
                ->where('gateway_ref', $d['order_id'])
                ->first();
            if ($payment) {
                $res = $this->subs->checkPayment($payment, $gw, force: true, source: 'owner_check');
                if ($res['activated']) {
                    $activatedSub = $res['subscription'];
                }
            }
        } else {
            $activatedSub = $this->subs->checkRecentPending($company, $gw, force: false, source: 'owner_check');
        }

        $state = $this->subs->state($company);

        return [
            'activated' => (bool) $activatedSub,
            'subscription' => $activatedSub ?: $state['subscription'],
        ];
    }
}
