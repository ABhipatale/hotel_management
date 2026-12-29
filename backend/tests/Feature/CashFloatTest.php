<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Support\BizTime;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Change money put in the drawer: its own book, never in sales, payments, expenses or profit. */
class CashFloatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Tenant::clear();
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function login(string $email, string $pw): array
    {
        return ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->postJson('/api/auth/login', ['email' => $email, 'password' => $pw])->assertOk()->json('token')];
    }

    private function owner(array $flags = ['cash_float_enabled' => true]): array
    {
        $admin = $this->login('admin@hms.test', 'Admin@12345');
        $id = Tenant::unscoped(fn () => Company::where('slug', 'hotel-atithi')->value('id'));
        $this->putJson("/api/admin/companies/$id", $flags, $admin)->assertOk();

        return $this->login('atithi@demo.test', 'Demo@12345');
    }

    private function staff(array $owner, string $role): array
    {
        $this->postJson('/api/staff', ['name' => $role, 'email' => "$role@x.test", 'password' => '123456', 'role' => $role], $owner)->assertCreated();

        return $this->login("$role@x.test", '123456');
    }

    public function test_it_is_off_until_the_platform_admin_switches_it_on(): void
    {
        $o = $this->login('atithi@demo.test', 'Demo@12345');
        $this->getJson('/api/auth/me', $o)->assertJsonPath('company.cash_float_enabled', false);
        $this->getJson('/api/cash-float', $o)->assertForbidden();
        $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 100], $o)->assertForbidden();
        $o = $this->owner();
        $this->getJson('/api/auth/me', $o)->assertJsonPath('company.cash_float_enabled', true);
        $this->getJson('/api/cash-float', $o)->assertOk()->assertJsonPath('balance', 0);
    }

    public function test_adding_and_taking_out_changes_only_its_own_balance(): void
    {
        $o = $this->owner();
        $books = fn () => [
            collect($this->getJson('/api/dashboard', $o)->assertOk()->json())->only('today_sales', 'month_sales', 'today_expenses', 'month_expenses', 'month_profit', 'payment_analytics')->all(),
            $this->getJson('/api/reports/pnl', $o)->assertOk()->json(), $this->getJson('/api/reports/payments', $o)->assertOk()->json(),
            $this->getJson('/api/reports/expenses', $o)->assertOk()->json(), $this->getJson('/api/reports/sales', $o)->assertOk()->json(),
        ];
        $before = $books();
        $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 1000, 'note' => 'Change'], $o)->assertCreated();
        $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 500.5], $o)->assertCreated();
        $this->postJson('/api/cash-float', ['type' => 'out', 'amount' => 300], $o)->assertCreated();
        $this->getJson('/api/cash-float', $o)->assertJsonPath('balance', 1200.5)->assertJsonPath('added', 1500.5)->assertJsonPath('taken', 300)->assertJsonCount(3, 'entries');
        $this->assertSame($before, $books());
    }

    public function test_dates_filter_the_list_but_not_the_balance(): void
    {
        $o = $this->owner();
        $old = BizTime::now()->subDays(40)->toDateString();
        $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 2000, 'entry_date' => $old], $o)->assertCreated();
        $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 100], $o)->assertCreated();
        $t = BizTime::today();
        $this->getJson("/api/cash-float?from=$t&to=$t", $o)->assertJsonPath('balance', 2100)->assertJsonPath('added', 100)->assertJsonCount(1, 'entries');
        $this->getJson("/api/cash-float?from=$old&to=$old", $o)->assertJsonPath('added', 2000)->assertJsonPath('entries.0.entry_date', $old);
        $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 1, 'entry_date' => BizTime::now()->addDay()->toDateString()], $o)->assertStatus(422);
    }

    public function test_cannot_take_out_more_than_there_is_or_delete_money_already_taken(): void
    {
        $o = $this->owner();
        $in = $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 500], $o)->assertCreated()->json('id');
        $this->postJson('/api/cash-float', ['type' => 'out', 'amount' => 501], $o)->assertStatus(422);
        $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 0], $o)->assertStatus(422);
        $out = $this->postJson('/api/cash-float', ['type' => 'out', 'amount' => 500], $o)->assertCreated()->json('id');
        $this->deleteJson("/api/cash-float/$in", [], $o)->assertStatus(422);
        $this->deleteJson("/api/cash-float/$out", [], $o)->assertNoContent();
        $this->deleteJson("/api/cash-float/$in", [], $o)->assertNoContent();
        $this->getJson('/api/cash-float', $o)->assertJsonPath('balance', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cash_float.delete', 'entity_id' => $in]);
    }

    public function test_waiters_have_no_access_and_another_hotel_sees_nothing(): void
    {
        $o = $this->owner();
        $id = $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 500], $o)->assertCreated()->json('id');
        $this->getJson('/api/cash-float', $this->staff($o, 'waiter'))->assertForbidden();

        $admin = $this->login('admin@hms.test', 'Admin@12345');
        $this->postJson('/api/admin/companies', ['company_name' => 'Other', 'owner_name' => 'X', 'phone' => '9876500000', 'email' => 'other@x.test', 'password' => 'Secret@123', 'billing_cycle' => 'monthly', 'cash_float_enabled' => true], $admin)
            ->assertCreated()->assertJsonPath('cash_float_enabled', true);
        $x = $this->login('other@x.test', 'Secret@123');
        $this->getJson('/api/cash-float', $x)->assertOk()->assertJsonPath('balance', 0)->assertJsonCount(0, 'entries');
        $this->deleteJson("/api/cash-float/$id", [], $x)->assertNotFound();
    }

    public function test_each_counter_has_its_own_change_money_and_its_manager_can_add_but_not_delete(): void
    {
        $o = $this->owner(['cash_float_enabled' => true, 'multi_counter' => true]);
        $c1 = $this->getJson('/api/auth/me', $o)->json('counters.0.id');
        $c2 = $this->postJson('/api/counters', ['name' => 'Second'], $o)->assertCreated()->json('id');
        $this->postJson('/api/staff', ['name' => 'M', 'email' => 'm@x.test', 'password' => '123456', 'role' => 'counter', 'branch_id' => $c2, 'branch_ids' => [$c2]], $o)->assertCreated();
        $m = $this->login('m@x.test', '123456');
        $id = $this->postJson('/api/cash-float', ['type' => 'in', 'amount' => 700], $m)->assertCreated()->json('id');
        $this->getJson('/api/cash-float', $m)->assertJsonPath('balance', 700)->assertJsonPath('entries.0.by', 'M');
        $this->getJson('/api/cash-float', $o + ['X-Counter-Id' => $c1])->assertJsonPath('balance', 0);
        $this->getJson('/api/cash-float', $o + ['X-Counter-Id' => $c2])->assertJsonPath('balance', 700);
        $this->deleteJson("/api/cash-float/$id", [], $m)->assertForbidden();
        $this->deleteJson("/api/cash-float/$id", [], $o + ['X-Counter-Id' => $c2])->assertNoContent();
    }
}
