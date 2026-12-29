<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change money: the owner's own cash put in the counter's drawer (and taken back out). It is a book of its own: never part of sales,
 * payments, expenses or profit. Switched on per company by the platform admin, off by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('cash_float_enabled')->default(false);
        });

        Schema::create('cash_float_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->string('type', 5);                  // in = put in the drawer, out = taken back
            $t->decimal('amount', 12, 2);
            $t->date('entry_date');
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['branch_id', 'entry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_float_entries');
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('cash_float_enabled'));
    }
};
