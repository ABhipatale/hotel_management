<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\InventoryItem;
use App\Support\Tenant;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Recipes: a paid bill takes what its dishes use off the stock; the platform admin switches it on per company. */
class RecipeStockTest extends TestCase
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

    private function owner(bool $on = true): array
    {
        $admin = $this->login('admin@hms.test', 'Admin@12345');
        $id = Tenant::unscoped(fn () => Company::where('slug', 'hotel-atithi')->value('id'));
        $this->putJson("/api/admin/companies/$id", ['recipe_stock_enabled' => $on], $admin)->assertOk()->assertJsonPath('recipe_stock_enabled', $on);

        return $this->login('atithi@demo.test', 'Demo@12345');
    }

    private function stock(array $o, string $name, float $qty, string $unit = 'kg', float $min = 0): int
    {
        return $this->postJson('/api/inventory', ['name' => $name, 'unit' => $unit, 'quantity' => $qty, 'min_quantity' => $min], $o)->assertCreated()->json('id');
    }

    private function qty(int $id): float
    {
        return (float) Tenant::unscoped(fn () => InventoryItem::find($id)->quantity);
    }

    private function sell(array $o, int $foodId, int $n): int
    {
        $res = $this->postJson('/api/orders', ['type' => 'takeaway', 'generate_bill' => true, 'items' => [['food_item_id' => $foodId, 'quantity' => $n]]], $o)->assertCreated();
        $this->postJson('/api/bills/'.$res->json('bill.id').'/pay', ['payments' => [['method' => 'cash', 'amount' => $res->json('bill.grand_total')]]], $o)->assertOk();

        return $res->json('bill.id');
    }

    public function test_it_is_off_until_the_platform_admin_switches_it_on(): void
    {
        $owner = $this->login('atithi@demo.test', 'Demo@12345');
        $this->postJson('/api/auth/login', ['email' => 'atithi@demo.test', 'password' => 'Demo@12345'])->assertJsonPath('company.recipe_stock_enabled', false);
        $this->getJson('/api/recipes', $owner)->assertForbidden();
        $owner = $this->owner();
        $this->getJson('/api/recipes', $owner)->assertOk();
    }

    public function test_paying_a_bill_takes_the_recipe_off_the_stock_with_unit_conversion(): void
    {
        $o = $this->owner();
        $food = $this->getJson('/api/menu/items', $o)->assertOk()->json('0.id');
        $paneer = $this->stock($o, 'Paneer', 5, 'kg');
        $oil = $this->stock($o, 'Oil', 2, 'l');
        $this->putJson("/api/recipes/$food", ['lines' => [
            ['inventory_item_id' => $paneer, 'quantity' => 150, 'unit' => 'g'],
            ['inventory_item_id' => $oil, 'quantity' => 20, 'unit' => 'ml'],
        ]], $o)->assertOk()->assertJsonCount(2, 'lines');

        $this->sell($o, $food, 3);
        $this->assertEqualsWithDelta(5 - 0.45, $this->qty($paneer), 0.0001);
        $this->assertEqualsWithDelta(2 - 0.06, $this->qty($oil), 0.0001);
        $this->getJson("/api/inventory/$paneer/transactions", $o)->assertOk()->assertJsonPath('0.type', 'out');

        // deleting the paid entry gives the stock back
        $order = $this->getJson('/api/entries', $o)->json('0.id') ?? null;
        $this->assertNotNull($order);
        $this->deleteJson("/api/entries/$order", [], $o)->assertNoContent();
        $this->assertEqualsWithDelta(5.0, $this->qty($paneer), 0.0001);
    }

    public function test_a_dish_without_a_recipe_or_with_the_switch_off_does_not_touch_the_stock(): void
    {
        $o = $this->owner(false);
        $food = $this->getJson('/api/menu/items', $o)->assertOk()->json('0.id');
        $rice = $this->stock($o, 'Rice', 5);
        $this->sell($o, $food, 2);
        $this->assertSame(5.0, $this->qty($rice));

        $o = $this->owner(true); // switched on, but the dish has no recipe
        $this->sell($o, $food, 2);
        $this->assertSame(5.0, $this->qty($rice));
    }

    public function test_the_low_stock_list_shows_what_is_running_out(): void
    {
        $o = $this->owner();
        $food = $this->getJson('/api/menu/items', $o)->assertOk()->json('0.id');
        $rice = $this->stock($o, 'Rice', 1, 'kg', 0.9);
        $this->putJson("/api/recipes/$food", ['lines' => [['inventory_item_id' => $rice, 'quantity' => 200, 'unit' => 'g']]], $o)->assertOk();
        $this->getJson('/api/recipes/low-stock', $o)->assertOk()->assertJsonCount(0);
        $this->sell($o, $food, 1);
        $this->assertEqualsWithDelta(0.8, $this->qty($rice), 0.0001);
        $this->getJson('/api/recipes/low-stock', $o)->assertOk()->assertJsonPath('0.name', 'Rice');
    }

    public function test_units_that_do_not_match_the_stock_item_are_refused(): void
    {
        $o = $this->owner();
        $food = $this->getJson('/api/menu/items', $o)->assertOk()->json('0.id');
        $oil = $this->stock($o, 'Oil', 2, 'l');
        $this->putJson("/api/recipes/$food", ['lines' => [['inventory_item_id' => $oil, 'quantity' => 20, 'unit' => 'g']]], $o)->assertStatus(422);
    }

    public function test_a_size_with_its_own_recipe_uses_that_recipe(): void
    {
        $o = $this->owner();
        $cat = $this->getJson('/api/menu/items', $o)->json('0.category_id');
        $food = $this->postJson('/api/menu/items', ['name' => 'Test Biryani', 'category_id' => $cat, 'price' => 200, 'gst_percent' => 0, 'variants' => [['name' => 'Half', 'price' => 120]]], $o)->assertCreated()->json();
        $rice = $this->stock($o, 'Rice', 5);
        $this->putJson('/api/recipes/'.$food['id'], ['lines' => [
            ['inventory_item_id' => $rice, 'quantity' => 200, 'unit' => 'g'],
            ['variant' => 'Half', 'inventory_item_id' => $rice, 'quantity' => 100, 'unit' => 'g'],
        ]], $o)->assertOk();
        $res = $this->postJson('/api/orders', ['type' => 'takeaway', 'generate_bill' => true, 'items' => [
            ['food_item_id' => $food['id'], 'quantity' => 1],
            ['food_item_id' => $food['id'], 'quantity' => 1, 'variant_id' => $food['variants'][0]['id']],
        ]], $o)->assertCreated();
        $this->assertSame(5.0, $this->qty($rice)); // not paid yet
        $this->postJson('/api/bills/'.$res->json('bill.id').'/pay', ['payments' => [['method' => 'cash', 'amount' => $res->json('bill.grand_total')]]], $o)->assertOk();
        $this->assertEqualsWithDelta(4.7, $this->qty($rice), 0.0001);
        $this->putJson("/api/inventory/$rice", ['unit' => 'l'], $o)->assertStatus(422); // recipes weigh it
    }

    public function test_home_shows_dish_sales_by_weekday_of_the_last_four_weeks(): void
    {
        $this->getJson('/api/dashboard/weekday-items', $this->login('atithi@demo.test', 'Demo@12345'))->assertForbidden();
        $o = $this->owner();
        $items = $this->getJson('/api/menu/items', $o)->json();
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-23 06:00', 'UTC')); // a Wednesday
        $at = function (int $food, int $n, string $utc) use ($o) {
            $bill = $this->sell($o, $food, $n);
            Tenant::unscoped(fn () => \App\Models\Order::whereKey(\App\Models\Bill::find($bill)->order_id)->update(['created_at' => $utc]));
        };
        $at($items[0]['id'], 2, '2026-12-21 08:00:00'); // Monday
        $at($items[0]['id'], 3, '2026-12-14 08:00:00'); // the Monday before: added together
        $at($items[1]['id'], 1, '2026-12-20 19:00:00'); // Sunday in UTC, already Monday 00:30 in India
        $at($items[1]['id'], 9, '2026-11-16 08:00:00'); // a Monday too long ago
        $this->postJson('/api/orders', ['type' => 'takeaway', 'items' => [['food_item_id' => $items[0]['id'], 'quantity' => 7]]], $o)->assertCreated(); // not paid

        $res = $this->getJson('/api/dashboard/weekday-items', $o)->assertOk()->assertJsonPath('today', 3)->assertJsonCount(7, 'days');
        $res->assertJsonPath('days.0.total', 6)->assertJsonPath('days.0.items.0.name', $items[0]['name'])->assertJsonPath('days.0.items.0.qty', 5)->assertJsonPath('days.0.items.1.qty', 1);
        $res->assertJsonPath('days.2.total', 0)->assertJsonPath('days.6.total', 0);
        \Carbon\Carbon::setTestNow();
    }
}
