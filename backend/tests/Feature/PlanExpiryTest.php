<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Support\BizTime;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Super admin: chosen expiry date, expired / expiring filters, payments added by hand and the monthly payment view. */
class PlanExpiryTest extends TestCase
{
    use RefreshDatabase;

    private array $admin;

    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Tenant::clear();
        $this->admin = $this->login('admin@hms.test', 'Admin@12345');
        $this->id = Company::where('email', 'atithi@demo.test')->value('id');
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function login(string $email, string $pw = 'Demo@12345'): array
    {
        return ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->postJson('/api/auth/login', ['email' => $email, 'password' => $pw])->assertOk()->json('token')];
    }

    private function day(int $add): string
    {
        return BizTime::now()->addDays($add)->toDateString();
    }

    private function endDay(): string
    {
        return BizTime::dateOf(Company::find($this->id)->currentSubscription->ends_at);
    }

    private function ids(string $plan): array
    {
        return collect($this->getJson("/api/admin/companies?plan=$plan", $this->admin)->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_changing_the_date_records_no_payment_and_reopens_an_expired_plan(): void
    {
        $payments = SubscriptionPayment::count();
        Subscription::where('company_id', $this->id)->update(['ends_at' => now()->subDay(), 'status' => 'expired']);
        $this->assertContains($this->id, $this->ids('expired'));
        $this->assertSame(1, $this->getJson('/api/admin/dashboard', $this->admin)->assertOk()->json('expired'));
        $owner = $this->login('atithi@demo.test');
        $this->getJson('/api/subscription', $owner)->assertJsonPath('expired', true);

        $this->patchJson("/api/admin/companies/{$this->id}/subscription", ['ends_on' => $this->day(5)], $this->admin)->assertOk();
        $this->assertSame($this->day(5), $this->endDay());
        $this->getJson('/api/subscription', $owner)->assertJsonPath('expired', false);
        $this->assertNotContains($this->id, $this->ids('expired'));
        $this->assertContains($this->id, $this->ids('expiring'));
        $this->assertSame($payments, SubscriptionPayment::count());
    }

    public function test_the_plan_works_until_the_end_of_the_chosen_day_and_past_dates_are_refused(): void
    {
        $url = "/api/admin/companies/{$this->id}/subscription";
        $this->patchJson($url, ['ends_on' => $this->day(-1)], $this->admin)->assertStatus(422);
        $this->patchJson($url, ['ends_on' => $this->day(0)], $this->admin)->assertOk();
        $this->assertTrue(Company::find($this->id)->currentSubscription->ends_at->isFuture());
        $this->patchJson($url, ['ends_on' => $this->day(9)], $this->login('atithi@demo.test'))->assertStatus(403);
    }

    public function test_renewing_uses_the_chosen_date_or_the_default_period(): void
    {
        $url = "/api/admin/companies/{$this->id}/subscription";
        $this->postJson($url, ['billing_cycle' => 'monthly', 'ends_on' => $this->day(45)], $this->admin)->assertSuccessful();
        $this->assertSame($this->day(45), $this->endDay());

        $end = Company::find($this->id)->currentSubscription->ends_at;
        $this->postJson($url, ['billing_cycle' => 'monthly'], $this->admin)->assertSuccessful();
        $this->assertSame(BizTime::dateOf($end->copy()->addMonth()), $this->endDay());

        // shortening a plan that was renewed early keeps it the current one
        $this->patchJson($url, ['ends_on' => $this->day(2)], $this->admin)->assertOk();
        $this->assertSame($this->day(2), $this->endDay());
    }

    public function test_a_new_company_can_start_with_a_chosen_date(): void
    {
        $id = $this->postJson('/api/admin/companies', ['company_name' => 'New', 'owner_name' => 'O', 'phone' => '9', 'email' => 'new@x.test', 'password' => '123456',
            'billing_cycle' => 'monthly', 'plan_ends_on' => $this->day(10)], $this->admin)->assertCreated()->json('id');
        $this->assertSame($this->day(10), BizTime::dateOf(Company::find($id)->currentSubscription->ends_at));

        $bare = $this->postJson('/api/admin/companies', ['company_name' => 'Bare', 'owner_name' => 'O', 'phone' => '9', 'email' => 'bare@x.test', 'password' => '123456'], $this->admin)->assertCreated()->json('id');
        $this->assertSame([$bare], $this->ids('none'));
        $this->patchJson("/api/admin/companies/$bare/subscription", ['ends_on' => $this->day(5)], $this->admin)->assertStatus(422);
    }

    public function test_payments_added_by_hand_show_in_their_month_and_leave_the_expiry_alone(): void
    {
        SubscriptionPayment::query()->delete();
        $end = $this->endDay();
        $url = "/api/admin/companies/{$this->id}/payments";
        $last = BizTime::now()->startOfMonth()->subDay();
        $this->postJson($url, ['amount' => 500, 'method' => 'razorpay', 'note' => 'pay_ABC'], $this->admin)->assertCreated();
        $this->postJson($url, ['amount' => 200, 'method' => 'cash'], $this->admin)->assertCreated();
        $this->postJson($url, ['amount' => 300, 'method' => 'upi', 'paid_on' => $last->toDateString()], $this->admin)->assertCreated();
        $this->postJson($url, ['amount' => 500, 'method' => 'razorpay', 'note' => 'pay_ABC'], $this->admin)->assertStatus(422); // same ID twice
        $this->postJson($url, ['amount' => 5, 'method' => 'cash', 'paid_on' => $this->day(1)], $this->admin)->assertStatus(422);
        $this->postJson($url, ['amount' => 5, 'method' => 'cash'], $this->login('atithi@demo.test'))->assertStatus(403);

        $now = $this->getJson('/api/admin/payments?month='.BizTime::now()->format('Y-m'), $this->admin)->assertOk();
        $this->assertCount(2, $now->json('data'));
        $this->assertEquals(['total' => 700, 'razorpay' => 500, 'other' => 200], $now->json('summary'));
        $prev = $this->getJson('/api/admin/payments?month='.$last->format('Y-m'), $this->admin)->assertOk();
        $this->assertEquals(300, $prev->json('summary.total'));
        $this->assertCount(3, $this->getJson('/api/admin/payments', $this->admin)->json('data'));
        $this->assertSame($end, $this->endDay());
    }
}
