<?php

namespace App\Services;

use App\Models\Company;
use App\Models\SubscriptionPayment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Razorpay integration for subscription purchases.
 *  - configured(): live keys are present (RAZORPAY_KEY_ID / RAZORPAY_KEY_SECRET in .env)
 *  - simulated():  no keys AND not production -> instant fake payment for local development / tests
 * In production without keys, purchases are refused (the platform admin can still grant subscriptions).
 */
class PaymentGateway
{
    public function configured(): bool
    {
        return filled(config('services.razorpay.key_id')) && filled(config('services.razorpay.key_secret'));
    }

    public function simulated(): bool
    {
        return ! $this->configured() && ! app()->environment('production');
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth((string) config('services.razorpay.key_id'), (string) config('services.razorpay.key_secret'))
            ->acceptJson()
            ->timeout(15)
            ->baseUrl('https://api.razorpay.com/v1');
    }

    /** Creates a Razorpay order for a pending payment and returns its id. The amount always comes from our DB. */
    public function createOrder(SubscriptionPayment $payment, Company $company): string
    {
        $res = $this->client()->post('/orders', [
            'amount' => (int) round(((float) $payment->amount) * 100), // paise
            'currency' => 'INR',
            'receipt' => $payment->invoice_no,
            'notes' => ['company_id' => (string) $company->id, 'cycle' => (string) $payment->billing_cycle],
        ]);

        if (! $res->successful() || ! $res->json('id')) {
            throw new \RuntimeException('Razorpay order creation failed (HTTP '.$res->status().')');
        }

        return (string) $res->json('id');
    }

    /** Fetches all payment attempts recorded against a Razorpay order. */
    public function fetchOrderPayments(string $orderId): array
    {
        $res = $this->client()->get("/orders/{$orderId}/payments");
        if (! $res->successful()) {
            throw new \RuntimeException('Razorpay order payments fetch failed (HTTP '.$res->status().')');
        }

        return (array) ($res->json('items') ?? []);
    }

    /** Fetches a single payment's authoritative state from Razorpay. */
    public function fetchPayment(string $paymentId): array
    {
        $res = $this->client()->get("/payments/{$paymentId}");
        if (! $res->successful() || ! $res->json('id')) {
            throw new \RuntimeException('Razorpay payment fetch failed (HTTP '.$res->status().')');
        }

        return (array) $res->json();
    }

    /** Captures an authorized Razorpay payment for the expected INR amount in paise. */
    public function capturePayment(string $paymentId, int $amountPaise): array
    {
        $res = $this->client()->post("/payments/{$paymentId}/capture", [
            'amount' => $amountPaise,
            'currency' => 'INR',
        ]);

        if ($res->status() === 400 && str_contains(strtolower((string) $res->json('error.description')), 'already been captured')) {
            return $this->fetchPayment($paymentId);
        }

        if (! $res->successful()) {
            throw new \RuntimeException('Razorpay payment capture failed (HTTP '.$res->status().')');
        }

        return (array) $res->json();
    }

    /** Checkout callback signature: HMAC-SHA256(order_id|payment_id, key_secret). */
    public function verifySignature(string $orderId, string $paymentId, string $signature): bool
    {
        $secret = (string) config('services.razorpay.key_secret');
        if ($secret === '' || $orderId === '' || $paymentId === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $orderId.'|'.$paymentId, $secret), $signature);
    }

    /** Webhook signature: HMAC-SHA256(raw body, webhook_secret). */
    public function verifyWebhook(string $body, string $signature): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');
        if ($secret === '' || $signature === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }
}
