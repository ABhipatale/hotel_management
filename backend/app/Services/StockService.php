<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\RecipeLine;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Recipe-based stock: a paid bill takes what its dishes use off the inventory; deleting the bill gives it back.
 * Never blocks a sale: a missing ingredient or an empty stock only shows up as low / negative stock for the owner.
 */
class StockService
{
    /** How many of the stock item's own unit one recipe unit is: 'g' -> 0.001 kg, 'ml' -> 0.001 l ... null = the units do not match. */
    public static function factor(string $from, string $to): ?float
    {
        $norm = fn (string $u) => match (strtolower(trim($u))) {
            'gm', 'gms', 'gram', 'grams', 'g' => 'g',
            'kilo', 'kilos', 'kilogram', 'kg', 'kgs' => 'kg',
            'millilitre', 'milliliter', 'ml' => 'ml',
            'litre', 'liter', 'ltr', 'l' => 'l',
            'piece', 'pieces', 'pc', 'pcs', 'nos', 'no' => 'pcs',
            default => strtolower(trim($u)),
        };
        [$a, $b] = [$norm($from), $norm($to)];
        if ($a === $b) {
            return 1.0;
        }
        $table = ['g' => ['kg', 0.001], 'kg' => ['g', 1000], 'ml' => ['l', 0.001], 'l' => ['ml', 1000]];

        return isset($table[$a]) && $table[$a][0] === $b ? (float) $table[$a][1] : null;
    }

    public function enabled(): bool
    {
        return (bool) Tenant::company()?->recipe_stock_enabled;
    }

    /** Take the used ingredients off the stock for a paid bill (once). Returns how many stock lines were changed. */
    public function consume(Bill $bill): int
    {
        return $this->enabled() ? DB::transaction(fn () => $this->takeOff($bill)) : 0;
    }

    private function takeOff(Bill $bill): int
    {
        Bill::lockForUpdate()->findOrFail($bill->id);
        if (InventoryTransaction::where('bill_id', $bill->id)->exists()) {
            return 0; // already taken off
        }
        $order = $bill->order()->with(['items' => fn ($q) => $q->where('status', '!=', 'cancelled')])->first();
        if (! $order || $order->items->isEmpty()) {
            return 0;
        }

        // ingredients per stock item: [inventory_item_id => quantity in that item's own unit]
        $use = [];
        $lines = RecipeLine::with('inventoryItem')->whereIn('food_item_id', $order->items->pluck('food_item_id')->filter()->unique())->get()->groupBy('food_item_id');
        foreach ($order->items as $oi) {
            $all = $lines[$oi->food_item_id] ?? collect();
            $mine = $all->filter(fn ($l) => $l->variant !== null && strcasecmp(trim($l->variant), trim((string) $oi->variant)) === 0);
            foreach ($mine->isNotEmpty() ? $mine : $all->whereNull('variant') as $l) {
                $stock = $this->stockFor($l->inventoryItem, $bill->branch_id);
                $f = $stock ? self::factor($l->unit, $stock->unit) : null;
                if ($f === null) {
                    continue;
                }
                $use[$stock->id] = ($use[$stock->id] ?? 0) + $l->quantity * $f * $oi->quantity;
            }
        }

        ksort($use); // always lock in the same order, so two bills paid together never block each other
        $n = 0;
        foreach ($use as $id => $qty) {
            $qty = round($qty, 3);
            if ($qty <= 0) {
                continue;
            }
            $item = InventoryItem::lockForUpdate()->find($id);
            $item->update(['quantity' => round((float) $item->quantity - $qty, 3)]);
            InventoryTransaction::create(['inventory_item_id' => $id, 'bill_id' => $bill->id, 'type' => 'out', 'quantity' => $qty, 'note' => 'Sold: bill '.$bill->bill_no]);
            $n++;
        }

        return $n;
    }

    /** Give back what a (deleted) bill took off the stock. */
    public function restore(int $billId): void
    {
        $rows = InventoryTransaction::where('bill_id', $billId)->get();
        DB::transaction(function () use ($rows) {
            foreach ($rows as $t) {
                if ($item = InventoryItem::lockForUpdate()->find($t->inventory_item_id)) {
                    $item->update(['quantity' => round((float) $item->quantity + (float) $t->quantity, 3)]);
                }
                $t->delete();
            }
        });
    }

    /** The recipe names a stock item of one branch; a bill of another branch uses that branch's item of the same name. */
    private function stockFor(?InventoryItem $item, int $branchId): ?InventoryItem
    {
        if (! $item) {
            return null;
        }
        if ((int) $item->branch_id === $branchId) {
            return $item;
        }

        return InventoryItem::where('branch_id', $branchId)->whereRaw('LOWER(name) = ?', [strtolower($item->name)])->first();
    }
}
