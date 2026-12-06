<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Kot;
use App\Models\Order;
use App\Support\BizTime;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "KOT not printed" alerts (company switch kot_unprinted_alert, platform admin only, off by default): kitchen slips a waiter's
 * phone did not print show up for the owner and counter manager, never for waiters or captains (GET /kots/unprinted), who print them and mark them
 * printed. The bar and the Print button are in the app (Layout / KotUnprintedBar / Orders).
 */
class KotUnprintedAlertTest extends TestCase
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

    private function companyId(): int
    {
        return Tenant::unscoped(fn () => Company::where('email', 'atithi@demo.test')->value('id'));
    }

    private function admin(array $data): void
    {
        $this->putJson('/api/admin/companies/'.$this->companyId(), $data, $this->login('admin@hms.test', 'Admin@12345'))->assertOk();
    }

    private function staff(array $owner, string $email, string $role, array $extra = []): array
    {
        $this->postJson('/api/staff', ['name' => ucfirst($role).' '.$email, 'email' => $email, 'password' => '123456', 'role' => $role] + $extra, $owner)->assertCreated();

        return $this->login($email, '123456');
    }

    private function line(array $h, int $index, int $qty = 1): array
    {
        return ['food_item_id' => $this->getJson('/api/menu/items', $h)->json("$index.id"), 'quantity' => $qty];
    }

    private function unprinted(array $h): \Illuminate\Support\Collection
    {
        return collect($this->getJson('/api/kots/unprinted', $h)->assertOk()->json('kots'));
    }

    public function test_it_is_off_by_default_and_only_the_platform_admin_switches_it(): void
    {
        $this->admin(['kot_enabled' => true, 'kot_print' => true]);
        $owner = $this->login('atithi@demo.test');
        $this->getJson('/api/auth/me', $owner)->assertOk()->assertJsonPath('company.kot_unprinted_alert', false);

        // a waiter's order that nobody printed: with the switch off nobody is told (the old behaviour)
        $waiter = $this->staff($owner, 'w@x.test', 'waiter');
        $table = $this->getJson('/api/tables', $owner)->json('0.id');
        $this->postJson('/api/orders', ['table_id' => $table, 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated();
        $this->assertCount(0, $this->unprinted($owner));

        // the owner cannot switch it on from Settings
        $this->postJson('/api/company', ['kot_unprinted_alert' => true], $owner)->assertOk();
        $this->assertFalse((bool) Tenant::unscoped(fn () => Company::find($this->companyId())->kot_unprinted_alert));

        $admin = $this->login('admin@hms.test', 'Admin@12345');
        $this->putJson('/api/admin/companies/'.$this->companyId(), ['kot_unprinted_alert' => true], $admin)->assertOk()->assertJsonPath('kot_unprinted_alert', true);
        $this->getJson('/api/auth/me', $owner)->assertOk()->assertJsonPath('company.kot_unprinted_alert', true);
        $this->assertCount(1, $this->unprinted($owner));
        $this->putJson('/api/admin/companies/'.$this->companyId(), ['city' => 'Pune'], $admin)->assertOk()->assertJsonPath('kot_unprinted_alert', true);
        $this->putJson('/api/admin/companies/'.$this->companyId(), ['kot_unprinted_alert' => 'yes please'], $admin)->assertStatus(422);

        // a new company gets it only when asked
        $base = ['owner_name' => 'Owner', 'password' => 'Secret@123', 'city' => 'Pune', 'kot_enabled' => true, 'kot_print' => true];
        $off = $this->postJson('/api/admin/companies', $base + ['company_name' => 'Plain Hotel', 'email' => 'plain@x.test', 'phone' => '9000000001'], $admin)->assertCreated()->json();
        $on = $this->postJson('/api/admin/companies', $base + ['company_name' => 'Alert Hotel', 'email' => 'alert@x.test', 'phone' => '9000000002', 'kot_unprinted_alert' => true], $admin)->assertCreated()->json();
        $this->assertFalse((bool) Tenant::unscoped(fn () => Company::find($off['id'])->kot_unprinted_alert));
        $this->assertTrue((bool) Tenant::unscoped(fn () => Company::find($on['id'])->kot_unprinted_alert));
    }

    public function test_it_does_nothing_without_printed_slips_or_without_kot(): void
    {
        $owner = $this->login('atithi@demo.test');
        $table = $this->getJson('/api/tables', $owner)->json('0.id');

        // KOT off: the list is empty (no error, so an app with an old copy of the company settings stays quiet)
        $this->admin(['kot_unprinted_alert' => true]);
        $this->postJson('/api/orders', ['table_id' => $table, 'items' => [$this->line($owner, 0)]], $owner)->assertCreated();
        $captain = $this->staff($owner, 'cap@x.test', 'captain');
        $this->assertCount(0, $this->unprinted($captain));
        $this->assertArrayNotHasKey('kots', $this->getJson('/api/orders', $owner)->json('0')); // order cards as before

        // kitchen screen only (no printed slips): nothing is "not printed"
        $this->admin(['kot_enabled' => true, 'kot_print' => false]);
        $waiter = $this->staff($owner, 'w@x.test', 'waiter');
        $t2 = $this->getJson('/api/tables', $owner)->json('1.id');
        $this->postJson('/api/orders', ['table_id' => $t2, 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated();
        $this->assertCount(0, $this->unprinted($owner));
    }

    public function test_a_waiters_unprinted_kot_reaches_the_owner_never_a_captain_until_someone_prints_it(): void
    {
        $this->admin(['kot_enabled' => true, 'kot_print' => true, 'kot_unprinted_alert' => true]);
        $owner = $this->login('atithi@demo.test');
        $waiter = $this->staff($owner, 'w@x.test', 'waiter');
        $captain = $this->staff($owner, 'cap@x.test', 'captain');
        $chef = $this->staff($owner, 'chef@x.test', 'chef');
        $table = $this->getJson('/api/tables', $owner)->json('0.id');

        // the waiter's phone does not print: the owner gets the full ticket, ready to print on their device
        $o = $this->postJson('/api/orders', ['table_id' => $table, 'items' => [$this->line($waiter, 0, 2), $this->line($waiter, 1)], 'notes' => 'less spicy'], $waiter)->assertCreated()->json();
        $list = $this->unprinted($owner);
        $this->assertCount(1, $list);
        $k1 = $list[0];
        $this->assertSame('new', $k1['type']);
        $this->assertSame(1, $k1['number']);
        $this->assertSame('waiter', $k1['sender']['role']);
        $this->assertSame($o['order_no'], $k1['order']['order_no']);
        $this->assertNotNull($k1['order']['table']['number']);
        $this->assertEqualsCanonicalizing([2, 1], collect($k1['items'])->pluck('quantity')->all());
        $this->assertArrayHasKey('name_mr', $k1['items'][0]); // a Marathi slip can be printed from it
        $this->assertIsInt($k1['age']);
        $this->assertGreaterThanOrEqual(0, $k1['age']);
        $this->assertCount(0, $this->unprinted($captain)); // captains are never alerted
        $this->assertCount(0, $this->unprinted($waiter)); // nobody is reminded of their own slip

        // more dishes for the same table make a second ticket, also not printed
        $this->postJson("/api/orders/{$o['id']}/items", ['items' => [$this->line($waiter, 2)]], $waiter)->assertOk();
        $this->assertSame([1, 2], $this->unprinted($owner)->pluck('number')->all());

        // the owner prints the first one: it is gone for everyone, and the order card shows which tickets were printed
        $this->postJson("/api/kots/{$k1['id']}/printed", [], $owner)->assertOk();
        $this->assertSame([2], $this->unprinted($owner)->pluck('number')->all());
        $this->assertCount(0, $this->getJson("/api/kots/unprinted?id={$k1['id']}", $owner)->assertOk()->json('kots')); // checked right before printing: not twice
        $cards = collect($this->getJson('/api/orders', $owner)->json())->firstWhere('id', $o['id'])['kots'];
        $this->assertNotNull(collect($cards)->firstWhere('number', 1)['printed_at']);
        $this->assertNull(collect($cards)->firstWhere('number', 2)['printed_at']);

        // once the kitchen has started a ticket, printing it is no longer asked for
        $k2 = $this->unprinted($owner)->first();
        $this->patchJson("/api/kots/{$k2['id']}/status", ['status' => 'cooking'], $chef)->assertOk();
        $this->assertCount(0, $this->unprinted($owner));

        // the owner's own order (owner chose not to print) is not announced to the owner, nor to a captain
        $t2 = $this->getJson('/api/tables', $owner)->json('1.id');
        $o2 = $this->postJson('/api/orders', ['table_id' => $t2, 'items' => [$this->line($owner, 0)]], $owner)->assertCreated()->json();
        $this->assertCount(0, $this->unprinted($owner));
        $this->assertCount(0, $this->unprinted($captain));
        // ...but the owner can still print it from the order card (asked for by id, whoever sent it)
        $own = collect(collect($this->getJson('/api/orders', $owner)->json())->firstWhere('id', $o2['id'])['kots'])->first();
        $this->assertSame([$own['id']], collect($this->getJson("/api/kots/unprinted?id={$own['id']}", $owner)->json('kots'))->pluck('id')->all());
        $this->getJson('/api/kots/unprinted?id=abc', $owner)->assertStatus(422);
        $this->assertCount(0, $this->getJson("/api/kots/unprinted?id={$own['id']}", $captain)->json('kots')); // a captain gets nothing, even by id

        // a cancelled order: the "stop" ticket for the kitchen is a slip to print too (shown on the order card)
        $this->patchJson("/api/orders/{$o['id']}/status", ['status' => 'cancelled'], $owner)->assertOk();
        $cancel = collect(collect($this->getJson('/api/orders?status=all', $owner)->json())->firstWhere('id', $o['id'])['kots'] ?? [])->firstWhere('type', 'cancel');
        if ($cancel) {
            $this->assertNull($cancel['printed_at']);
        }

        // after 3 hours an unprinted ticket stops being announced
        $this->postJson('/api/orders', ['table_id' => $table, 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated();
        $this->travel(4)->hours();
        $this->assertCount(0, $this->unprinted($owner));

        // a chef has no access to the list
        $this->getJson('/api/kots/unprinted', $chef)->assertForbidden();
    }

    public function test_each_counter_sees_only_its_own_unprinted_tickets(): void
    {
        $admin = $this->login('admin@hms.test', 'Admin@12345');
        $id = $this->companyId();
        $this->putJson("/api/admin/companies/$id", ['multi_counter' => true, 'kot_enabled' => true, 'kot_print' => true, 'kot_unprinted_alert' => true], $admin)->assertOk();
        $this->postJson("/api/admin/companies/$id/counters", ['name' => 'Counter 2'], $admin)->assertCreated();
        $owner = $this->login('atithi@demo.test');
        [$c1, $c2] = collect($this->getJson('/api/auth/me', $owner)->json('counters'))->pluck('id')->all();

        $w1 = $this->staff($owner, 'w1@x.test', 'waiter', ['branch_id' => $c1]);
        $m1 = $this->staff($owner, 'm1@x.test', 'counter', ['branch_id' => $c1]);
        $m2 = $this->staff($owner, 'm2@x.test', 'counter', ['branch_id' => $c2]);
        $table = $this->getJson('/api/tables', $w1)->json('0.id');
        $this->postJson('/api/orders', ['table_id' => $table, 'items' => [$this->line($w1, 0)]], $w1)->assertCreated();

        $this->assertCount(1, $this->unprinted($m1));
        $this->assertCount(0, $this->unprinted($m2));
        $this->assertCount(1, $this->unprinted($owner)); // all counters
        $this->assertCount(0, $this->unprinted($owner + ['X-Counter-Id' => $c2]));
        $kot = $this->unprinted($m1)->first();
        $this->assertCount(0, $this->getJson("/api/kots/unprinted?id={$kot['id']}", $m2)->json('kots')); // not even by id
        $this->postJson("/api/kots/{$kot['id']}/printed", [], $m2)->assertNotFound();
        $this->assertSame(1, Kot::withoutGlobalScopes()->whereNull('printed_at')->count());
    }

    public function test_a_counter_manager_on_two_counters_is_alerted_about_the_counter_they_work_on_and_a_captain_never(): void
    {
        $admin = $this->login('admin@hms.test', 'Admin@12345');
        $id = $this->companyId();
        $this->putJson("/api/admin/companies/$id", ['multi_counter' => true, 'kot_enabled' => true, 'kot_print' => true, 'kot_unprinted_alert' => true], $admin)->assertOk();
        $this->postJson("/api/admin/companies/$id/counters", ['name' => 'Counter 2'], $admin)->assertCreated();
        $owner = $this->login('atithi@demo.test');
        [$c1, $c2] = collect($this->getJson('/api/auth/me', $owner)->json('counters'))->pluck('id')->all();
        $w1 = $this->staff($owner, 'w1@x.test', 'waiter', ['branch_id' => $c1, 'branch_ids' => [$c1]]);
        $w2 = $this->staff($owner, 'w2@x.test', 'waiter', ['branch_id' => $c2, 'branch_ids' => [$c2]]);
        $captain = $this->staff($owner, 'mgr@x.test', 'counter', ['branch_id' => $c1, 'branch_ids' => [$c1, $c2]]); // a counter manager on both counters
        $only1 = $this->staff($owner, 'mgr1@x.test', 'counter', ['branch_id' => $c1, 'branch_ids' => [$c1]]);
        $realCaptain = $this->staff($owner, 'cap@x.test', 'captain', ['branch_id' => $c1, 'branch_ids' => [$c1, $c2]]);

        $this->postJson('/api/tables', ['number' => '1', 'capacity' => 4], $owner + ['X-Counter-Id' => $c2])->assertCreated();
        $t1 = $this->getJson('/api/tables', $w1)->json('0.id');
        $t2 = $this->getJson('/api/tables', $w2)->json('0.id');
        $dish = $this->getJson('/api/menu/items', $w1)->json('0.id');
        $o1 = $this->postJson('/api/orders', ['table_id' => $t1, 'items' => [['food_item_id' => $dish, 'quantity' => 1]]], $w1)->assertCreated()->json('id');
        $o2 = $this->postJson('/api/orders', ['table_id' => $t2, 'items' => [['food_item_id' => $dish, 'quantity' => 2]]], $w2)->assertCreated()->json('id');

        $this->assertSame([$o1], $this->unprinted($captain)->pluck('order_id')->all()); // the main counter
        $this->assertSame([$o1], $this->unprinted($captain + ['X-Counter-Id' => $c1])->pluck('order_id')->all());
        $this->assertSame([$o2], $this->unprinted($captain + ['X-Counter-Id' => $c2])->pluck('order_id')->all()); // after switching
        $this->assertSame([$o1], $this->unprinted($only1 + ['X-Counter-Id' => $c2])->pluck('order_id')->all()); // not theirs: the header is ignored

        $this->assertCount(0, $this->unprinted($realCaptain)); // captains are never alerted
        $this->assertCount(0, $this->unprinted($realCaptain + ['X-Counter-Id' => $c2]));

        // printing follows the same rule
        $k2 = $this->unprinted($captain + ['X-Counter-Id' => $c2])->first()['id'];
        $this->postJson("/api/kots/$k2/printed", [], $only1 + ['X-Counter-Id' => $c2])->assertNotFound();
        $this->postJson("/api/kots/$k2/printed", [], $captain + ['X-Counter-Id' => $c2])->assertOk();
        $this->assertCount(0, $this->unprinted($captain + ['X-Counter-Id' => $c2]));
        $this->assertSame([$o1], $this->unprinted($captain)->pluck('order_id')->all());
    }

    public function test_the_newest_tickets_are_listed_when_many_wait(): void
    {
        $this->admin(['kot_enabled' => true, 'kot_print' => true, 'kot_unprinted_alert' => true]);
        $owner = $this->login('atithi@demo.test');
        $waiter = $this->staff($owner, 'w@x.test', 'waiter');
        $table = $this->getJson('/api/tables', $owner)->json('0.id');
        $dish = $this->getJson('/api/menu/items', $waiter)->json('0.id');
        $o = $this->postJson('/api/orders', ['table_id' => $table, 'items' => [['food_item_id' => $dish, 'quantity' => 1]]], $waiter)->assertCreated()->json();
        for ($i = 0; $i < 22; $i++) {
            $this->postJson("/api/orders/{$o['id']}/items", ['items' => [['food_item_id' => $dish, 'quantity' => 1]]], $waiter)->assertOk();
        }

        // 23 wait, 20 are sent: the newest ones (a new slip must always be announced), in the order they were made
        $this->assertSame(range(4, 23), $this->unprinted($owner)->pluck('number')->all());
    }

    /** Bills the order and takes the whole amount in cash. */
    private function billAndPay(int $order, array $by): void
    {
        $bill = $this->postJson("/api/orders/$order/bill", [], $by)->assertSuccessful();
        $this->postJson("/api/bills/{$bill->json('id')}/pay", ['payments' => [['method' => 'cash', 'amount' => (float) $bill->json('grand_total')]]], $by)->assertSuccessful();
    }

    private function ticket(int $order): Kot
    {
        return Tenant::unscoped(fn () => Kot::where('order_id', $order)->latest('id')->firstOrFail());
    }

    public function test_a_waiters_parcel_paid_before_its_slip_was_printed_is_still_alerted_until_someone_prints_it(): void
    {
        $this->admin(['kot_enabled' => true, 'kot_print' => true, 'kot_unprinted_alert' => true]);
        $owner = $this->login('atithi@demo.test');
        $waiter = $this->staff($owner, 'w@x.test', 'waiter');
        $captain = $this->staff($owner, 'c@x.test', 'captain');
        $id = $this->postJson('/api/orders', ['type' => 'takeaway', 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated()->json('id');
        $this->assertNotContains($this->unprinted($owner)->firstWhere('order_id', $id)['order']['status'], ['paid', 'cancelled']);

        // paid at once: the kitchen has not cooked it yet, so the alert stays and says where the app finds the order
        $this->billAndPay($id, $waiter);
        $alert = $this->unprinted($owner)->firstWhere('order_id', $id);
        $this->assertSame('paid', $alert['order']['status']);
        $this->assertCount(0, $this->unprinted($captain)); // captains are never alerted
        $this->assertContains($alert['id'], collect($this->getJson('/api/kots', $owner)->json())->pluck('id')); // and it stays on the kitchen board
        $this->assertNotContains($id, collect($this->getJson('/api/orders?open=1', $owner)->json())->pluck('id'));
        $card = collect($this->getJson('/api/orders?date='.BizTime::today(), $owner)->json())->firstWhere('id', $id); // "All today" on the Orders page
        $this->assertSame(['new', null], [$card['kots'][0]['status'], $card['kots'][0]['printed_at']]);

        // printed: nobody is alerted any more and it leaves the kitchen board, like any billed order
        $this->postJson("/api/kots/{$alert['id']}/printed", [], $owner)->assertOk();
        $this->assertCount(0, $this->unprinted($owner));
        $this->assertCount(0, $this->unprinted($captain));
        $this->assertSame('served', $this->ticket($id)->status);
        $this->assertSame('paid', Tenant::unscoped(fn () => Order::findOrFail($id)->status));
    }

    public function test_every_other_billed_order_closes_its_tickets_as_before(): void
    {
        $this->admin(['kot_enabled' => true, 'kot_print' => true, 'kot_unprinted_alert' => true]);
        $owner = $this->login('atithi@demo.test');
        $waiter = $this->staff($owner, 'w@x.test', 'waiter');
        $captain = $this->staff($owner, 'c@x.test', 'captain');
        $table = $this->getJson('/api/tables', $owner)->json('0.id');

        // a table's bill comes after the meal
        $dineIn = $this->postJson('/api/orders', ['table_id' => $table, 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated()->json('id');
        $this->billAndPay($dineIn, $waiter);
        $this->assertSame('served', $this->ticket($dineIn)->status);

        // the owner's own counter sale, billed in one step
        $own = $this->postJson('/api/orders', ['type' => 'takeaway', 'generate_bill' => true, 'items' => [$this->line($owner, 0)]], $owner)->assertCreated()->json('id');
        $this->assertSame('served', $this->ticket($own)->status);
        $this->assertCount(0, $this->unprinted($captain));

        // a waiter's parcel whose slip was printed (or that the kitchen started) before it was paid
        $printed = $this->postJson('/api/orders', ['type' => 'takeaway', 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated()->json('id');
        $this->postJson("/api/kots/{$this->ticket($printed)->id}/printed", [], $waiter)->assertOk();
        $this->assertSame('new', $this->ticket($printed)->status); // not billed yet: printing alone never closes a ticket
        $this->billAndPay($printed, $waiter);
        $this->assertSame('served', $this->ticket($printed)->status);
        $cooking = $this->postJson('/api/orders', ['type' => 'takeaway', 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated()->json('id');
        $this->patchJson("/api/kots/{$this->ticket($cooking)->id}/status", ['status' => 'cooking'], $owner)->assertOk();
        $this->billAndPay($cooking, $waiter);
        $this->assertSame('served', $this->ticket($cooking)->status);

        // dishes added after the bill are a new ticket: printing it does not close it
        $late = $this->postJson('/api/orders', ['type' => 'takeaway', 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated()->json('id');
        $this->postJson("/api/orders/$late/bill", [], $waiter)->assertSuccessful();
        $this->travel(5)->seconds();
        $this->putJson("/api/orders/$late/items", ['items' => [$this->line($waiter, 0), $this->line($waiter, 1)]], $owner)->assertOk();
        $this->postJson("/api/kots/{$this->ticket($late)->id}/printed", [], $owner)->assertOk();
        $this->assertSame('new', $this->ticket($late)->status);

        // switch off: a waiter's unprinted parcel closes with its bill too
        $this->admin(['kot_unprinted_alert' => false]);
        $off = $this->postJson('/api/orders', ['type' => 'takeaway', 'items' => [$this->line($waiter, 0)]], $waiter)->assertCreated()->json('id');
        $this->billAndPay($off, $waiter);
        $this->assertSame('served', $this->ticket($off)->status);
    }
}
