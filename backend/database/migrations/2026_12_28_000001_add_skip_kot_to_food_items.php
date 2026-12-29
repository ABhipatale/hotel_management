<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dishes that never need a kitchen slip (water bottle, cold drink ...). Off for every existing dish, so nothing changes until the owner ticks it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('food_items', fn (Blueprint $t) => $t->boolean('skip_kot')->default(false));
    }

    public function down(): void
    {
        Schema::table('food_items', fn (Blueprint $t) => $t->dropColumn('skip_kot'));
    }
};
