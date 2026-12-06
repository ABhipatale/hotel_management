<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Whoever serves a table can finish it: a waiter sees every open order of a table, can make its bill, and must then find that bill
 * on the Bills page to collect the money. (The list had only bills of orders the waiter started, so "Collect" on a table started by
 * the owner, a colleague or a customer's QR order opened nothing and the table stayed busy.) Nothing else of colleagues is shown.
 */
class WaiterCollectBillTest extends TestCase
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

    private function login(string $email, string $pw = 'Demo@12345'): array
    {
        return ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->postJson('/api/auth/login', ['email' => $email, 'password' => $pw])->assertOk()->json('token')];
    }

    private function waiter(array $owner, string $email): array
    {
        $this->postJson('/api/staff', ['name' => "Waiter $email", 'email' => $email, 'password' => '123456', 'role' => 'waiter'], $owner)->assertCreated();

        return $this->login($email, '123456');
    }

    private function order(array $by, ?int $table, array $extra = []): int
    {
        $dish = $this->getJson('/api/menu/items', $by)->json('0.id');

        return $this->postJson('/api/orders', ($table ? ['table_id' => $table] : ['type' => 'takeaway']) + ['items' => [['food_item_id' => $dish, 'quantity' => 1]]] + $extra, $by)->assertCreated()->json('id');
    }

    private function bill(int $order, array $by): array
    {
        return $this->postJson("/api/orders/$order/bill", [], $by)->assertSuccessful()->json();
    }

    private function pay(array $bill, array $by): void
    {
        $this->postJson("/api/bills/{$bill['id']}/pay", ['payments' => [['method' => 'cash', 'amount' => (float) $bill['grand_total']]]], $by)->assertSuccessful();
    }

    /** @return array<int, int> */
    private function listed(array $by, string $query = ''): array
    {
        return collect($this->getJson('/api/bills'.$query, $by)->assertOk()->json())->pluck('id')->sort()->values()->all();
    }

    public function test_a_waiter_collects_the_bill_of_a_table_that_someone_else_started(): void
    {
        $owner = $this->login('atithi@demo.test');
        $waiter = $this->waiter($owner, 'w1@x.test');
        $colleague = $this->waiter($owner, 'w2@x.test');
        $table = $this->getJson('/api/tables', $owner)->json('0.id');
        $order = $this->order($owner, $table);

        // the waiter sees the table's order and makes its bill, so "Collect" must find it
        $this->assertContains($order, collect($this->getJson('/api/orders?open=1', $waiter)->json())->pluck('id'));
        $bill = $this->bill($order, $waiter);
        $this->assertSame([$bill['id']], $this->listed($waiter, '?status=unpaid'));
        $this->assertSame([$bill['id']], $this->listed($colleague, '?status=unpaid')); // whoever is at the table can take the money

        $this->pay($bill, $waiter);
        $this->assertSame('available', collect($this->getJson('/api/tables', $waiter)->json())->firstWhere('id', $table)['status']);
        $this->assertSame([], $this->listed($waiter, '?status=unpaid'));
        $this->assertSame([$bill['id']], $this->listed($waiter, '?status=paid')); // to print the receipt again
        $this->assertSame([], $this->listed($colleague)); // paid: a colleague's business again
    }

    public function test_a_waiter_who_only_took_the_money_still_finds_the_receipt(): void
    {
        $owner = $this->login('atithi@demo.test');
        $waiter = $this->waiter($owner, 'w1@x.test');
        $table = $this->getJson('/api/tables', $owner)->json('0.id');
        $bill = $this->bill($this->order($owner, $table), $owner);

        $this->assertSame([$bill['id']], $this->listed($waiter, '?status=unpaid'));
        $this->pay($bill, $waiter);
        $this->assertSame([$bill['id']], $this->listed($waiter, '?status=paid'));
    }

    public function test_a_waiter_still_does_not_see_colleagues_paid_or_takeaway_bills(): void
    {
        $owner = $this->login('atithi@demo.test');
        $waiter = $this->waiter($owner, 'w1@x.test');
        $colleague = $this->waiter($owner, 'w2@x.test');
        $tables = $this->getJson('/api/tables', $owner)->json();

        $counterSale = $this->order($owner, null, ['generate_bill' => true]); // unpaid, no table
        $paid = $this->bill($this->order($colleague, $tables[1]['id']), $colleague);
        $this->pay($paid, $colleague);
        $own = $this->bill($this->order($waiter, null), $waiter);
        $this->assertSame([$own['id']], $this->listed($waiter));
        $this->assertSame([$paid['id']], $this->listed($colleague));
        $this->assertCount(3, $this->listed($owner));

        // another company's unpaid table bill stays invisible
        $friends = $this->login('friends@demo.test');
        $other = $this->bill($this->order($friends, $this->getJson('/api/tables', $friends)->json('0.id')), $friends);
        $this->assertNotContains($other['id'], $this->listed($waiter));
        $this->assertNotContains($own['id'], $this->listed($this->login('waiter.friends@demo.test')));
        $this->assertGreaterThan(0, $counterSale);
    }

    public function test_a_waiter_sees_only_their_own_counters_unpaid_table_bills(): void
    {
        $admin = $this->login('admin@hms.test', 'Admin@12345');
        $company = Company::where('email', 'atithi@demo.test')->value('id');
        $this->putJson("/api/admin/companies/$company", ['multi_counter' => true], $admin)->assertOk();
        $this->postJson("/api/admin/companies/$company/counters", ['name' => 'Counter 2'], $admin)->assertCreated();
        $owner = $this->login('atithi@demo.test');
        [$c1, $c2] = collect($this->getJson('/api/auth/me', $owner)->json('counters'))->pluck('id')->all();
        foreach ([$c1 => 'one@x.test', $c2 => 'two@x.test'] as $branch => $email) {
            $this->postJson('/api/staff', ['name' => $email, 'email' => $email, 'password' => '123456', 'role' => 'waiter', 'branch_id' => $branch, 'branch_ids' => [$branch]], $owner)->assertCreated();
        }
        $at2 = $owner + ['X-Counter-Id' => (string) $c2];
        $table = $this->postJson('/api/tables', ['number' => '9', 'capacity' => 4], $at2)->assertCreated()->json('id');
        $bill = $this->bill($this->order($at2, $table), $at2);

        $this->assertSame([], $this->listed($this->login('one@x.test', '123456')));
        $this->assertSame([$bill['id']], $this->listed($this->login('two@x.test', '123456'), '?status=unpaid'));
    }
}
