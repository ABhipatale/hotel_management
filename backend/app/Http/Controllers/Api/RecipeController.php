<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FoodItem;
use App\Models\InventoryItem;
use App\Models\RecipeLine;
use App\Services\StockService;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Dish recipes (what one plate uses from the stock) and the "running low" list. A paid bill takes the used amounts off the
 * inventory by itself (StockService). Switched on per company by the platform admin.
 */
class RecipeController extends Controller
{
    private function on(): void
    {
        abort_unless(Tenant::company()?->recipe_stock_enabled, 403, 'Recipes are not enabled for this hotel. Ask the platform admin to switch them on.');
    }

    /** Every dish with how many ingredients its recipe has (0 = no recipe yet, so selling it does not touch the stock). */
    public function index()
    {
        $this->on();
        $counts = RecipeLine::select('food_item_id', DB::raw('count(*) as n'))->groupBy('food_item_id')->pluck('n', 'food_item_id');

        return FoodItem::inMenuOrder()->with('variants:id,food_item_id,name')->get(['id', 'name', 'name_mr', 'code', 'base_variant_name'])
            ->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->name, 'name_mr' => $f->name_mr, 'code' => $f->code,
                'base_variant_name' => $f->baseVariantLabel(),
                'variants' => $f->variants->pluck('name')->values(),
                'ingredients' => (int) ($counts[$f->id] ?? 0),
            ]);
    }

    public function show(int $foodItemId)
    {
        $this->on();
        FoodItem::findOrFail($foodItemId);

        return ['lines' => RecipeLine::with('inventoryItem:id,name,unit')->where('food_item_id', $foodItemId)->orderBy('id')->get()
            ->map(fn ($l) => ['variant' => $l->variant, 'inventory_item_id' => $l->inventory_item_id, 'name' => $l->inventoryItem?->name, 'stock_unit' => $l->inventoryItem?->unit, 'quantity' => (float) $l->quantity, 'unit' => $l->unit])];
    }

    /** Replace the whole recipe of a dish. */
    public function save(Request $r, int $foodItemId)
    {
        $this->on();
        $food = FoodItem::findOrFail($foodItemId);
        $d = $r->validate([
            'lines' => 'present|array|max:60',
            'lines.*.variant' => 'nullable|string|max:120',
            'lines.*.inventory_item_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|gt:0|max:1000000',
            'lines.*.unit' => 'required|string|max:10',
        ]);
        $stock = InventoryItem::whereIn('id', collect($d['lines'])->pluck('inventory_item_id'))->get()->keyBy('id');
        foreach ($d['lines'] as $i => $l) {
            $item = $stock[$l['inventory_item_id']] ?? null;
            abort_unless($item, 422, 'Pick the ingredient from your stock list.');
            abort_if(StockService::factor($l['unit'], $item->unit) === null, 422, "{$item->name} is kept in {$item->unit}: use g / kg for weight, ml / l for liquids, or the same unit.");
        }

        DB::transaction(function () use ($food, $d) {
            RecipeLine::where('food_item_id', $food->id)->delete();
            foreach ($d['lines'] as $l) {
                RecipeLine::create(['food_item_id' => $food->id, 'variant' => ($l['variant'] ?? '') !== '' ? $l['variant'] : null, 'inventory_item_id' => $l['inventory_item_id'], 'quantity' => $l['quantity'], 'unit' => $l['unit']]);
            }
        });

        return $this->show($food->id);
    }

    /** Stock used in recipes that is at or below its alert level (the owner's "running low" reminder). */
    public function low(Request $r)
    {
        $this->on();
        // by name: a recipe made with one counter's stock also counts for the same ingredient of the other counters
        $used = InventoryItem::whereIn('id', RecipeLine::select('inventory_item_id'))->pluck('name')->unique();

        return InventoryItem::where('branch_id', $this->branch($r))->whereIn('name', $used)->whereColumn('quantity', '<=', 'min_quantity')->orderBy('name')
            ->get(['id', 'name', 'unit', 'quantity', 'min_quantity']);
    }
}
