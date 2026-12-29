<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Kot;
use App\Models\Order;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "KOT not needed" on a dish (water bottle, cold drink ...): it is ordered and billed as always, but the kitchen gets no slip for it. */
class SkipKotTest extends TestCase
{
    use RefreshDatabase;

    private array $o;
    private int $food;
    private int $water;
    private int $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Tenant::clear();
        $this->kot(true);
        $this->o = $this->login('atithi@demo.test');
        $items = $this->getJson('/api/menu/items', $this->o)->assertOk()->json();
        [$this->food, $this->water] = [$items[0]['id'], $items[1]['id']];
        $this->assertFalse($items[1]['skip_kot']);
        $this->mark(true);
        $this->table = $this->getJson('/api/tables', $this->o)->json('0.id');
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

    private function kot(bool $on): void
    {
        $id = Company::where('email', 'atithi@demo.test')->value('id');
        $this->putJson("/api/admin/companies/$id", ['kot_enabled' => $on, 'kot_print' => $on], $this->login('admin@hms.test', 'Admin@12345'))->assertOk();
    }

    private function mark(bool $on): void
    {
        $this->postJson("/api/menu/items/{$this->water}", ['skip_kot' => $on ? '1' : '0'], $this->o)->assertOk()->assertJsonPath('skip_kot', $on);
    }

    private function l(int $id, int $qty = 1): array
    {
        return ['food_item_id' => $id, 'quantity' => $qty];
    }

    private function order(array $items, array $more = [])
    {
        return $this->postJson('/api/orders', ['table_id' => $this->table, 'items' => $items] + $more, $this->o);
    }

    private function kots(): int
    {
        return Kot::withoutGlobalScopes()->count();
    }

    public function test_an_order_of_only_such_dishes_makes_no_slip_but_is_billed(): void
    {
        $r = $this->order([$this->l($this->water, 2)])->assertCreated()->assertJsonPath('kot', null);
        $this->assertSame(0, $this->kots());
        $this->postJson('/api/orders/'.$r->json('id').'/bill', [], $this->o)->assertSuccessful()->assertJsonCount(1, 'items')->assertJsonPath('items.0.quantity', 2);
    }

    public function test_a_mixed_order_prints_only_the_cooked_dishes(): void
    {
        $r = $this->order([$this->l($this->food), $this->l($this->water)])->assertCreated();
        $r->assertJsonCount(1, 'kot.items')->assertJsonCount(2, 'items');
        $this->assertSame(1, $this->kots());
    }

    public function test_adding_one_to_a_running_table_does_not_bring_back_the_earlier_slip_or_reopen_the_order(): void
    {
        $r = $this->order([$this->l($this->food)])->assertCreated();
        $this->patchJson('/api/kots/'.$r->json('kot.id').'/status', ['status' => 'served'], $this->o)->assertOk();
        $this->order([$this->l($this->water)])->assertCreated()->assertJsonPath('merged', true)->assertJsonPath('kot', null);
        $this->postJson('/api/orders/'.$r->json('id').'/items', ['items' => [$this->l($this->water)]], $this->o)->assertOk();
        $this->assertSame('served', Order::withoutGlobalScopes()->find($r->json('id'))->status);
        // a dish that is cooked still works as always
        $this->order([$this->l($this->food)])->assertCreated()->assertJsonPath('kot.number', 2);
        $this->assertSame('preparing', Order::withoutGlobalScopes()->find($r->json('id'))->status);
    }

    public function test_a_retried_offline_order_does_not_bring_back_the_earlier_slip(): void
    {
        $this->order([$this->l($this->food)])->assertCreated();
        $this->travel(5)->minutes();
        $this->order([$this->l($this->water)], ['client_ref' => 'abc'])->assertCreated()->assertJsonPath('kot', null);
        $this->order([$this->l($this->water)], ['client_ref' => 'abc'])->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('kot', null);
        $this->order([$this->l($this->food)], ['client_ref' => 'def'])->assertCreated()->assertJsonPath('kot.number', 2);
        $this->order([$this->l($this->food)], ['client_ref' => 'def'])->assertOk()->assertJsonPath('kot.number', 2);
    }

    public function test_editing_the_quantity_makes_no_new_or_stop_slip(): void
    {
        $id = $this->order([$this->l($this->food), $this->l($this->water)])->assertCreated()->json('id');
        $base = [$this->l($this->food), $this->l($this->water)];
        $this->putJson("/api/orders/$id/items", ['items' => [$this->l($this->food), $this->l($this->water, 3)], 'base' => $base], $this->o)->assertOk()->assertJsonCount(0, 'kots');
        $this->putJson("/api/orders/$id/items", ['items' => [$this->l($this->food)], 'base' => [$this->l($this->food), $this->l($this->water, 3)]], $this->o)->assertOk()->assertJsonCount(0, 'kots');
        $this->assertSame(1, $this->kots());
    }

    public function test_a_dish_marked_after_it_was_sent_still_gets_its_stop_slip(): void
    {
        $this->mark(false);
        $id = $this->order([$this->l($this->food), $this->l($this->water)])->assertCreated()->assertJsonCount(2, 'kot.items')->json('id');
        $this->mark(true);
        $this->putJson("/api/orders/$id/items", ['items' => [$this->l($this->food)]], $this->o)->assertOk()->assertJsonCount(1, 'kots')->assertJsonPath('kots.0.type', 'cancel');
    }

    public function test_with_kot_off_the_mark_changes_nothing(): void
    {
        $this->kot(false);
        $id = $this->order([$this->l($this->food)])->assertCreated()->json('id');
        $this->patchJson("/api/orders/$id/status", ['status' => 'served'], $this->o)->assertOk();
        $this->order([$this->l($this->water)])->assertCreated();
        $this->assertSame('preparing', Order::withoutGlobalScopes()->find($id)->status); // as it always was without KOT
    }
}
