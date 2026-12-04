<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payment_events', function (Blueprint $t) {
            $t->id();
            $t->string('event_id', 120)->nullable()->unique();
            $t->string('event', 80);
            $t->string('order_id', 120)->nullable()->index();
            $t->string('payment_id', 120)->nullable()->index();
            $t->unsignedBigInteger('company_id')->nullable()->index();
            $t->string('result', 40);
            $t->string('note', 255)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_events');
    }
};
