<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentEvent;
use App\Models\SubscriptionPayment;
use App\Services\PaymentGateway;
use App\Services\SubscriptionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Razorpay -> us. Settles purchases, captures authorized payments, and records refunds idempotently. */
class PaymentWebhookController extends Controller
{
    public function razorpay(Request $r, PaymentGateway $gw, SubscriptionService $subs)
    {
        abort_unless($gw->verifyWebhook($r->getContent(), (string) $r->header('X-Razorpay-Signature')), 400, 'Invalid signature.');

        $event = (string) $r->input('event', '');
        $eventId = trim((string) $r->header('X-Razorpay-Event-Id', '')) ?: null;
        $orderId = $r->input('payload.order.entity.id') ?? $r->input('payload.payment.entity.order_id');
        $paymentId = $r->input('payload.refund.entity.payment_id') ?? $r->input('payload.payment.entity.id');

        $eventRow = null;
        if ($eventId !== null) {
            try {
                $eventRow = PaymentEvent::create([
                    'event_id' => Str::limit($eventId, 120, ''),
                    'event' => Str::limit($event, 80, ''),
                    'order_id' => $orderId ? Str::limit((string) $orderId, 120, '') : null,
                    'payment_id' => $paymentId ? Str::limit((string) $paymentId, 120, '') : null,
                    'result' => 'processing',
                ]);
            } catch (UniqueConstraintViolationException) {
                // A repeat. Process it again only if the first try died mid-way (row stuck on "processing").
                $eventRow = PaymentEvent::where('event_id', Str::limit($eventId, 120, ''))->first();
                $stuck = $eventRow && $eventRow->result === 'processing' && $eventRow->updated_at?->lt(now()->subMinute());
                if (! $stuck) {
                    return response()->json(['ok' => true, 'duplicate' => true]);
                }
                $eventRow->touch();
            }
        }

        try {
            return $this->handle($r, $gw, $subs, $event, $orderId, $paymentId, $eventRow);
        } catch (\Throwable $e) {
            // Forget the event so Razorpay's retry (it gets a 500) is processed instead of skipped as a repeat.
            $eventRow?->delete();
            throw $e;
        }
    }

    private function handle(Request $r, PaymentGateway $gw, SubscriptionService $subs, string $event, $orderId, $paymentId, ?PaymentEvent $eventRow)
    {

        $recordResult = function (string $result, ?int $companyId = null, ?string $note = null) use ($eventRow, $event, $orderId, $paymentId): void {
            $attrs = [
                'company_id' => $companyId,
                'result' => $result,
                'note' => $note ? Str::limit($note, 255, '') : null,
            ];
            if ($eventRow) {
                $eventRow->update($attrs);
            } else {
                PaymentEvent::create($attrs + [
                    'event_id' => null,
                    'event' => Str::limit($event, 80, ''),
                    'order_id' => $orderId ? Str::limit((string) $orderId, 120, '') : null,
                    'payment_id' => $paymentId ? Str::limit((string) $paymentId, 120, '') : null,
                ]);
            }
        };

        if (in_array($event, ['payment.authorized', 'payment.captured', 'order.paid'], true)) {
            $payment = $orderId ? SubscriptionPayment::where('gateway', 'razorpay')->where('gateway_ref', $orderId)->first() : null;
            if (! $payment) {
                Log::warning('Razorpay webhook: unknown order', ['event' => $event, 'order_id' => $orderId, 'payment_id' => $paymentId]);
                $recordResult('needs_review', null, 'Unknown order');

                return response()->json(['ok' => true]);
            }

            $rzPayment = $r->input('payload.payment.entity');
            if (! is_array($rzPayment)) {
                $orderEntity = (array) $r->input('payload.order.entity', []);
                $rzPayment = [
                    'id' => null,
                    'order_id' => $orderId,
                    'amount' => $orderEntity['amount_paid'] ?? $orderEntity['amount'] ?? 0,
                    'currency' => $orderEntity['currency'] ?? 'INR',
                    'status' => strtolower((string) ($orderEntity['status'] ?? 'paid')) === 'paid' ? 'captured' : (string) ($orderEntity['status'] ?? ''),
                ];
            } elseif (! isset($rzPayment['status'])) {
                $rzPayment['status'] = $event === 'payment.authorized' ? 'authorized' : 'captured';
            }

            $res = $subs->settle($payment, $rzPayment, $gw, 'webhook:'.$event);
            $recordResult($res['result'], $payment->company_id, $res['note']);
            if ($res['result'] === 'needs_review') {
                Log::warning('Razorpay webhook needs review', [
                    'event' => $event,
                    'order_id' => $orderId,
                    'payment_id' => $paymentId,
                    'company_id' => $payment->company_id,
                    'note' => $res['note'],
                ]);
            }

            return response()->json(['ok' => true]);
        }

        if ($event === 'payment.failed') {
            $payment = $orderId ? SubscriptionPayment::where('gateway', 'razorpay')->where('gateway_ref', $orderId)->first() : null;
            if (! $payment) {
                $recordResult('ignored', null, 'Unknown order');

                return response()->json(['ok' => true]);
            }

            if ($payment->status === 'pending') {
                $desc = $r->input('payload.payment.entity.error_description');
                $payment->forceFill([
                    'gateway_payment_id' => $paymentId ?: $payment->gateway_payment_id,
                    'status' => 'failed',
                    'note' => $desc ? Str::limit((string) $desc, 255, '') : $payment->note,
                ])->save();
            }
            $recordResult('failed', $payment->company_id, $r->input('payload.payment.entity.error_description'));

            return response()->json(['ok' => true]);
        }

        if ($event === 'refund.processed') {
            $refundEntity = (array) $r->input('payload.refund.entity', []);
            $payEntity = (array) $r->input('payload.payment.entity', []);
            $refundId = (string) ($refundEntity['id'] ?? '');
            $payId = (string) ($refundEntity['payment_id'] ?? $payEntity['id'] ?? '');
            $ordId = (string) ($payEntity['order_id'] ?? $orderId ?? '');

            $payment = $payId !== '' ? SubscriptionPayment::where('gateway', 'razorpay')->where('gateway_payment_id', $payId)->first() : null;
            if (! $payment && $ordId !== '') {
                $payment = SubscriptionPayment::where('gateway', 'razorpay')->where('gateway_ref', $ordId)->first();
            }
            if (! $payment && $payId !== '' && $gw->configured()) {
                try {
                    $fetched = $gw->fetchPayment($payId);
                    $ordId = (string) ($fetched['order_id'] ?? '');
                    if ($ordId !== '') {
                        $payment = SubscriptionPayment::where('gateway', 'razorpay')->where('gateway_ref', $ordId)->first();
                    }
                    $payEntity = $fetched;
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            if (! $payment) {
                Log::warning('Razorpay refund webhook: payment not found', ['refund_id' => $refundId, 'payment_id' => $payId]);
                $recordResult('needs_review', null, 'Refund for unknown payment');

                return response()->json(['ok' => true]);
            }

            $totalPaise = isset($payEntity['amount_refunded'])
                ? (int) $payEntity['amount_refunded']
                : ((int) round(((float) $payment->refunded_amount) * 100) + (int) ($refundEntity['amount'] ?? 0));

            $subs->recordRefund($payment, $totalPaise, $refundId ?: null, $payId ?: null);
            $recordResult('refunded', $payment->company_id, $refundId ?: null);

            return response()->json(['ok' => true]);
        }

        $recordResult('ignored');

        // Always 200 for valid signatures so Razorpay does not keep retrying events we ignore
        return response()->json(['ok' => true]);
    }
}
