<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('subscription_payments', function (Blueprint $t) {
            $t->string('gateway_payment_id', 120)->nullable()->after('gateway_ref')->index();
            $t->decimal('refunded_amount', 10, 2)->default(0)->after('amount');
            $t->string('review_note', 255)->nullable()->after('note');
            $t->timestamp('checked_at')->nullable()->after('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscription_payments', function (Blueprint $t) {
            $t->dropIndex(['gateway_payment_id']);
            $t->dropColumn(['gateway_payment_id', 'refunded_amount', 'review_note', 'checked_at']);
        });
    }
};
