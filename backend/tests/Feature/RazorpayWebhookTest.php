<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\PaymentEvent;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Covers Razorpay webhook hardening: deduplication, capture, refunds, check recovery, and edge cases. */
class RazorpayWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Tenant::clear();
        config([
            'services.razorpay.key_id' => 'rzp_test_x',
            'services.razorpay.key_secret' => 'sekret',
            'services.razorpay.webhook_secret' => 'whsec',
        ]);
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function h(string $email, string $pw): array
    {
        return ['Authorization' => 'Bearer '.$this->postJson('/api/auth/login', ['email' => $email, 'password' => $pw])->assertOk()->json('token')];
    }

    private function pendingCompany(string $name = 'Webhook Co', string $email = 'wh@test.dev'): array
    {
        $this->postJson('/api/admin/companies', [
            'company_name' => $name, 'owner_name' => 'Sam', 'phone' => '9000000010', 'email' => $email, 'password' => 'Secret123',
        ], $this->h('admin@hms.test', 'Admin@12345'))->assertCreated();

        return $this->h($email, 'Secret123');
    }

    private function sendWebhook(array $payload, ?string $eventId = null)
    {
        $body = json_encode($payload);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec'),
        ];
        if ($eventId !== null) {
            $server['HTTP_X_RAZORPAY_EVENT_ID'] = $eventId;
        }

        return $this->call('POST', '/api/webhooks/razorpay', [], [], [], $server, $body);
    }

    public function test_repeated_event_id_and_out_of_order_webhooks_activate_once(): void
    {
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_WH1'], 200)]);
        $o = $this->pendingCompany();
        $co = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk();
        $paise = $co->json('amount_paise');

        // order.paid arrives first
        $this->sendWebhook([
            'event' => 'order.paid',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_1', 'order_id' => 'order_WH1', 'amount' => $paise, 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_1')->assertOk();

        $companyId = Company::where('email', 'wh@test.dev')->value('id');
        $this->assertSame(1, Subscription::where('company_id', $companyId)->count());
        $this->assertSame('pay_1', SubscriptionPayment::where('gateway_ref', 'order_WH1')->value('gateway_payment_id'));
        $this->assertSame('activated', PaymentEvent::where('event_id', 'evt_1')->value('result'));

        // Exact same event id delivered twice -> deduplicated immediately
        $this->sendWebhook([
            'event' => 'order.paid',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_1', 'order_id' => 'order_WH1', 'amount' => $paise, 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_1')->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, Subscription::where('company_id', $companyId)->count());

        // payment.captured arrives afterwards with a new event id -> idempotent repeat
        $this->sendWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_1', 'order_id' => 'order_WH1', 'amount' => $paise, 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_2')->assertOk();
        $this->assertSame(1, Subscription::where('company_id', $companyId)->count());
        $this->assertSame('repeat', PaymentEvent::where('event_id', 'evt_2')->value('result'));
    }

    public function test_a_webhook_that_crashed_is_processed_again_when_razorpay_retries(): void
    {
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_CRASH'], 200)]);
        $o = $this->pendingCompany();
        $paise = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk()->json('amount_paise');
        $payload = ['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_c', 'order_id' => 'order_CRASH', 'amount' => $paise, 'currency' => 'INR', 'status' => 'captured']]]];

        // First delivery dies half way (e.g. a database error) -> 500, so Razorpay will retry
        $this->app->instance(\App\Services\SubscriptionService::class, new class extends \App\Services\SubscriptionService {
            public function settle(SubscriptionPayment $payment, array $rzPayment, \App\Services\PaymentGateway $gw, string $source = 'razorpay'): array
            {
                throw new \RuntimeException('database went away');
            }
        });
        $this->sendWebhook($payload, 'evt_crash')->assertStatus(500);
        $this->assertNull(PaymentEvent::where('event_id', 'evt_crash')->first());
        $this->getJson('/api/tables', $o)->assertStatus(402);

        // The retry with the same event id is processed, not skipped as a repeat
        $this->app->forgetInstance(\App\Services\SubscriptionService::class);
        $this->sendWebhook($payload, 'evt_crash')->assertOk()->assertJsonMissing(['duplicate' => true]);
        $this->assertSame('activated', PaymentEvent::where('event_id', 'evt_crash')->value('result'));
        $this->getJson('/api/tables', $o)->assertOk();
    }

    public function test_an_event_stuck_on_processing_is_taken_over_by_the_retry(): void
    {
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_STUCK'], 200)]);
        $o = $this->pendingCompany();
        $paise = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk()->json('amount_paise');
        $payload = ['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_s', 'order_id' => 'order_STUCK', 'amount' => $paise, 'currency' => 'INR', 'status' => 'captured']]]];

        // PHP was killed mid-way earlier: the row says "processing" and nothing was activated
        $row = PaymentEvent::create(['event_id' => 'evt_stuck', 'event' => 'payment.captured', 'result' => 'processing']);
        PaymentEvent::whereKey($row->id)->update(['updated_at' => now()->subMinutes(5)]);

        $this->sendWebhook($payload, 'evt_stuck')->assertOk();
        $this->assertSame('activated', PaymentEvent::where('event_id', 'evt_stuck')->value('result'));
        $this->getJson('/api/tables', $o)->assertOk();

        // A repeat of a finished event is still skipped
        $this->sendWebhook($payload, 'evt_stuck')->assertOk()->assertJsonPath('duplicate', true);
    }

    public function test_check_endpoint_cannot_touch_another_companys_order(): void
    {
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::sequence()->push(['id' => 'order_A'], 200),
            'api.razorpay.com/v1/orders/order_A/payments' => Http::response(['items' => []], 200),
        ]);
        $a = $this->pendingCompany('Co A', 'a@test.dev');
        $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $a)->assertOk();
        $b = $this->pendingCompany('Co B', 'b@test.dev');

        $this->postJson('/api/subscription/check', ['order_id' => 'order_A'], $b)->assertOk()->assertJsonPath('activated', false);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'order_A/payments'));
        $this->postJson('/api/admin/payments/1/check', [], $b)->assertStatus(403);
    }

    public function test_wrong_amount_unknown_order_and_deleted_company_return_200_and_record_review(): void
    {
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_BAD1'], 200)]);
        $o = $this->pendingCompany('Del Co', 'del@test.dev');
        $co = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk();
        $companyId = Company::where('email', 'del@test.dev')->value('id');

        // Wrong amount
        $this->sendWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_bad', 'order_id' => 'order_BAD1', 'amount' => 100, 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_wrong')->assertOk();
        $this->assertSame('needs_review', PaymentEvent::where('event_id', 'evt_wrong')->value('result'));
        $this->assertNotNull(SubscriptionPayment::where('gateway_ref', 'order_BAD1')->value('review_note'));
        $this->getJson('/api/tables', $o)->assertStatus(402);

        // Unknown order
        $this->sendWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_unk', 'order_id' => 'order_UNKNOWN', 'amount' => 50000, 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_unk')->assertOk();
        $this->assertSame('needs_review', PaymentEvent::where('event_id', 'evt_unk')->value('result'));

        // Deleted company
        $admin = $this->h('admin@hms.test', 'Admin@12345');
        $this->deleteJson("/api/admin/companies/{$companyId}", [], $admin)->assertNoContent();
        $this->sendWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_del', 'order_id' => 'order_BAD1', 'amount' => $co->json('amount_paise'), 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_del')->assertOk();
        $this->assertSame('needs_review', PaymentEvent::where('event_id', 'evt_del')->value('result'));
        $this->assertSame('Company deleted', PaymentEvent::where('event_id', 'evt_del')->value('note'));
    }

    public function test_authorized_payment_is_captured_and_capture_failure_does_not_activate(): void
    {
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::sequence()
                ->push(['id' => 'order_AUTH_OK'], 200)
                ->push(['id' => 'order_AUTH_FAIL'], 200),
            'api.razorpay.com/v1/payments/pay_auth_ok/capture' => Http::response([
                'id' => 'pay_auth_ok', 'order_id' => 'order_AUTH_OK', 'amount' => 50000, 'currency' => 'INR', 'status' => 'captured',
            ], 200),
            'api.razorpay.com/v1/payments/pay_auth_fail/capture' => Http::response(['error' => ['description' => 'Capture failed']], 500),
        ]);

        $o = $this->pendingCompany('Cap Co', 'cap@test.dev');
        $co1 = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk();

        // Capture succeeds -> activates
        $this->sendWebhook([
            'event' => 'payment.authorized',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_auth_ok', 'order_id' => 'order_AUTH_OK', 'amount' => $co1->json('amount_paise'), 'currency' => 'INR', 'status' => 'authorized']]],
        ], 'evt_cap_ok')->assertOk();
        $this->getJson('/api/tables', $o)->assertOk();
        $this->assertSame('activated', PaymentEvent::where('event_id', 'evt_cap_ok')->value('result'));

        // Second checkout for yearly -> capture fails -> no second subscription
        $co2 = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'yearly'], $o)->assertOk();
        $this->sendWebhook([
            'event' => 'payment.authorized',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_auth_fail', 'order_id' => 'order_AUTH_FAIL', 'amount' => $co2->json('amount_paise'), 'currency' => 'INR', 'status' => 'authorized']]],
        ], 'evt_cap_fail')->assertOk();
        $this->assertSame('needs_review', PaymentEvent::where('event_id', 'evt_cap_fail')->value('result'));
        $this->assertSame('pending', SubscriptionPayment::where('gateway_ref', 'order_AUTH_FAIL')->value('status'));
    }

    public function test_check_endpoint_and_admin_check_recover_missed_webhook_and_settle_failed_row(): void
    {
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_CHK1'], 200),
            'api.razorpay.com/v1/orders/order_CHK1/payments' => Http::sequence()
                ->push(['items' => []], 200)
                ->push(['items' => [['id' => 'pay_chk1', 'order_id' => 'order_CHK1', 'amount' => 50000, 'currency' => 'INR', 'status' => 'captured']]], 200),
        ]);

        $o = $this->pendingCompany('Check Co', 'chk@test.dev');
        $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk();

        // Payment failed webhook arrives first (user later succeeded via UPI on same order)
        $this->sendWebhook([
            'event' => 'payment.failed',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_fail0', 'order_id' => 'order_CHK1', 'error_description' => 'UPI timeout']]],
        ], 'evt_fail0')->assertOk();
        $row = SubscriptionPayment::where('gateway_ref', 'order_CHK1')->firstOrFail();
        $this->assertSame('failed', $row->status);

        // First check: nothing on Razorpay yet
        $this->postJson('/api/subscription/check', ['order_id' => 'order_CHK1'], $o)->assertOk()->assertJsonPath('activated', false);

        // Second check via admin button: Razorpay shows captured payment -> settles even though row was 'failed'
        $admin = $this->h('admin@hms.test', 'Admin@12345');
        $this->postJson("/api/admin/payments/{$row->id}/check", [], $admin)
            ->assertOk()
            ->assertJsonPath('activated', true)
            ->assertJsonPath('payment.status', 'paid')
            ->assertJsonPath('payment.gateway_payment_id', 'pay_chk1');

        $this->getJson('/api/tables', $o)->assertOk();
    }

    public function test_two_payments_stack_periods_and_refund_subtracts_admin_revenue(): void
    {
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::sequence()
                ->push(['id' => 'order_S1'], 200)
                ->push(['id' => 'order_S2'], 200),
        ]);

        $o = $this->pendingCompany('Stack Co', 'stack@test.dev');
        $c1 = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk();
        $this->sendWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_s1', 'order_id' => 'order_S1', 'amount' => $c1->json('amount_paise'), 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_s1')->assertOk();

        $c2 = $this->postJson('/api/subscription/checkout', ['billing_cycle' => 'monthly'], $o)->assertOk();
        $this->sendWebhook([
            'event' => 'payment.captured',
            'payload' => ['payment' => ['entity' => ['id' => 'pay_s2', 'order_id' => 'order_S2', 'amount' => $c2->json('amount_paise'), 'currency' => 'INR', 'status' => 'captured']]],
        ], 'evt_s2')->assertOk();

        $companyId = Company::where('email', 'stack@test.dev')->value('id');
        $latestSub = Subscription::where('company_id', $companyId)->latest('id')->firstOrFail();
        // Two monthly subscriptions stacked = ~2 months from now
        $this->assertTrue($latestSub->ends_at->gt(now()->addDays(50)));

        $admin = $this->h('admin@hms.test', 'Admin@12345');
        $revBefore = (float) $this->getJson('/api/admin/dashboard', $admin)->assertOk()->json('revenue_total');
        $this->assertEquals(1000.0, $revBefore);

        // Partial refund of ₹200 on pay_s1 -> status stays paid, refunded_amount = 200, revenue drops by 200
        $this->sendWebhook([
            'event' => 'refund.processed',
            'payload' => [
                'refund' => ['entity' => ['id' => 'rfnd_1', 'payment_id' => 'pay_s1', 'amount' => 20000]],
                'payment' => ['entity' => ['id' => 'pay_s1', 'order_id' => 'order_S1', 'amount_refunded' => 20000]],
            ],
        ], 'evt_ref1')->assertOk();

        $p1 = SubscriptionPayment::where('gateway_payment_id', 'pay_s1')->firstOrFail();
        $this->assertSame('paid', $p1->status);
        $this->assertEquals(200.0, (float) $p1->refunded_amount);
        $this->assertEquals(800.0, (float) $this->getJson('/api/admin/dashboard', $admin)->json('revenue_total'));

        // Full refund on pay_s2 -> status becomes refunded, revenue drops by another 500 (to 300), subscription remains active
        $this->sendWebhook([
            'event' => 'refund.processed',
            'payload' => [
                'refund' => ['entity' => ['id' => 'rfnd_2', 'payment_id' => 'pay_s2', 'amount' => 50000]],
                'payment' => ['entity' => ['id' => 'pay_s2', 'order_id' => 'order_S2', 'amount_refunded' => 50000]],
            ],
        ], 'evt_ref2')->assertOk();

        $p2 = SubscriptionPayment::where('gateway_payment_id', 'pay_s2')->firstOrFail();
        $this->assertSame('refunded', $p2->status);
        $this->assertEquals(500.0, (float) $p2->refunded_amount);
        $this->assertEquals(300.0, (float) $this->getJson('/api/admin/dashboard', $admin)->json('revenue_total'));
        $this->assertSame(2, AuditLog::where('action', 'subscription.refund')->count());
        $this->getJson('/api/tables', $o)->assertOk();
    }
}
