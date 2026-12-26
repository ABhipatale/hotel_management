<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recipes: what a dish uses from the stock (Paneer Chilli = 150 g paneer + 20 g onion ...). When a bill is paid, the used amounts are
 * taken off the stock automatically and the owner sees what is running low. Switched on per company by the platform admin.
 * Off by default, so every existing company keeps today's behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('recipe_stock_enabled')->default(false);
        });

        Schema::create('recipe_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('food_item_id')->constrained()->cascadeOnDelete();
            $t->string('variant', 120)->nullable();            // null = every size; a name = only that size (e.g. "Half")
            $t->foreignId('inventory_item_id')->constrained()->cascadeOnDelete();
            $t->decimal('quantity', 12, 3);                    // used by ONE plate, in `unit`
            $t->string('unit', 10);                            // g | kg | ml | l | pcs ... (converted to the stock item's own unit)
            $t->timestamps();
            $t->index(['food_item_id', 'variant']);
        });

        Schema::table('inventory_transactions', function (Blueprint $t) {
            $t->unsignedBigInteger('bill_id')->nullable()->index(); // stock taken off by a paid bill (given back if that bill is deleted)
        });
    }

    public function down(): void
    {
        Schema::table('inventory_transactions', fn (Blueprint $t) => $t->dropColumn('bill_id'));
        Schema::dropIfExists('recipe_lines');
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('recipe_stock_enabled'));
    }
};
