<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NFC & AI Google Reviews. Only NEW tables: no existing table is changed. The business itself stays in `companies`
 * (its name, logo, address and public slug are reused); everything here hangs off company_id.
 * Customer feedback, generated texts and customer GPS positions are never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Platform-wide values changed in the admin panel (key => JSON); anything missing falls back to config/reviews.php
        Schema::create('review_settings', function (Blueprint $t) {
            $t->id();
            $t->string('key', 60)->unique();
            $t->json('value')->nullable();
            $t->timestamps();
        });

        Schema::create('business_review_settings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $t->boolean('is_enabled')->default(false);             // public review page on / off
            $t->string('category', 40)->default('restaurant');     // key of a business type
            $t->string('area', 80)->nullable();
            $t->decimal('latitude', 10, 7)->nullable();
            $t->decimal('longitude', 10, 7)->nullable();
            $t->string('google_review_url', 500)->nullable();
            $t->string('cover_path')->nullable();
            $t->json('languages')->nullable();                     // languages offered to the customer (null = all)
            $t->boolean('bill_qr_enabled')->default(false);        // review QR on thermal bills
            $t->string('bill_qr_language', 4)->default('auto');    // auto | en | mr | hi
            $t->boolean('ai_enabled')->default(true);              // platform admin's switch for this business
            $t->unsignedInteger('ai_daily_limit')->nullable();     // null = platform default
            $t->unsignedInteger('ai_monthly_limit')->nullable();
            $t->timestamps();
            $t->index(['is_enabled', 'latitude', 'longitude'], 'brs_enabled_lat_lng_index');
        });

        Schema::create('review_nfc_cards', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('serial')->unique();
            $t->string('code', 20)->unique();                      // AB000001: printed on lists, safe to read aloud
            $t->string('token', 40)->unique();                     // AB000001-XXXXXXXXXX: what the card's URL holds (cannot be guessed)
            $t->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $t->enum('status', ['unassigned', 'active', 'inactive', 'lost', 'damaged', 'replaced'])->default('unassigned');
            $t->string('label', 80)->nullable();
            $t->foreignId('replaced_by_id')->nullable()->constrained('review_nfc_cards')->nullOnDelete();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('assigned_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'status']);
            $t->index('status');
        });

        Schema::create('review_visit_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('nfc_card_id')->nullable()->constrained('review_nfc_cards')->nullOnDelete();
            $t->string('type', 20);                                // visit | google_click | copy
            $t->string('channel', 12);                             // nfc | qr | bill | business | link
            $t->timestamp('created_at')->nullable();
            $t->index(['company_id', 'created_at']);
            $t->index(['created_at', 'type']);
            $t->index(['nfc_card_id', 'created_at']);
        });

        Schema::create('review_ai_providers', function (Blueprint $t) {
            $t->id();
            $t->string('key', 30)->unique();                       // gemini | openai | openrouter (address: config/reviews.php)
            $t->string('model', 120)->nullable();                  // null = the model in .env
            $t->text('api_key')->nullable();                       // encrypted; null = the key in .env
            $t->boolean('is_enabled')->default(false);             // the administrator's approval to use this provider
            $t->boolean('is_paid')->default(true);
            $t->unsignedSmallInteger('priority')->default(10);     // failover order
            $t->decimal('input_price', 10, 4)->default(0);         // USD per 1M tokens, for the estimated cost
            $t->decimal('output_price', 10, 4)->default(0);
            $t->string('last_error', 60)->nullable();
            $t->timestamp('last_error_at')->nullable();
            $t->timestamp('last_ok_at')->nullable();
            $t->timestamps();
        });

        Schema::create('review_ai_usage_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete(); // null = the admin's connection test
            $t->string('provider', 30);
            $t->string('model', 120)->nullable();
            $t->string('language', 2)->nullable();
            $t->boolean('success');
            $t->string('error_code', 60)->nullable();
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->decimal('cost_usd', 12, 6)->default(0);
            $t->unsignedInteger('latency_ms')->default(0);
            $t->timestamp('created_at')->nullable();
            $t->index(['company_id', 'created_at']);
            $t->index(['created_at', 'success']);
        });

        Schema::create('review_ai_quota_counters', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 30);                               // global | company:12
            $t->string('period', 12);                              // d:2026-12-26 | m:2026-12
            $t->unsignedInteger('used')->default(0);
            $t->timestamps();
            $t->unique(['scope', 'period']);
        });

        // What can be sold, at which price (the platform admin edits it; nothing is priced in the code)
        Schema::create('review_features', function (Blueprint $t) {
            $t->id();
            $t->string('key', 30)->unique();
            $t->boolean('is_included')->default(false);            // part of every ABill subscription
            $t->decimal('price_once', 10, 2)->nullable();
            $t->decimal('price_monthly', 10, 2)->nullable();
            $t->decimal('price_yearly', 10, 2)->nullable();
            $t->unsignedInteger('included_quantity')->nullable();  // nfc_card: cards a business may have (null = no limit)
            $t->timestamps();
        });

        Schema::create('review_subscription_features', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('feature', 30);
            $t->boolean('is_active')->default(true);               // false = switched off for this business even if included
            $t->string('billing_cycle', 10)->nullable();           // once | monthly | yearly
            $t->unsignedInteger('quantity')->default(1);           // extra_cards: how many
            $t->dateTime('ends_at')->nullable();                   // null = no end
            $t->unsignedBigInteger('granted_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'feature']);
        });

        $now = now();
        DB::table('review_ai_providers')->insert([
            ['key' => 'gemini', 'is_enabled' => true, 'is_paid' => false, 'priority' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'openai', 'is_enabled' => false, 'is_paid' => true, 'priority' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'openrouter', 'is_enabled' => false, 'is_paid' => true, 'priority' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('review_features')->insert([
            ['key' => 'google_review', 'is_included' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'nfc_card', 'is_included' => true, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'ai_assistant', 'is_included' => false, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'advanced_analytics', 'is_included' => false, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'extra_cards', 'is_included' => false, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        foreach (['review_subscription_features', 'review_features', 'review_ai_quota_counters', 'review_ai_usage_logs', 'review_ai_providers', 'review_visit_events', 'review_nfc_cards', 'business_review_settings', 'review_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
