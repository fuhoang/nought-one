<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_test_checkout_associations', function (Blueprint $table) {
            $table->string('provider_session_id', 208)->primary();
            $table->string('provider_subscription_id', 100)->unique();
            $table->uuid('checkout_attempt_id')->unique();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider_account_id', 100);
            $table->string('provider_customer_id', 100);
            $table->string('provider_price_id', 100);
        });
    }

    public function down(): void
    {
        if (DB::table('stripe_test_checkout_associations')->exists()) {
            throw new RuntimeException('Cannot roll back while verified Stripe Checkout associations exist.');
        }

        Schema::dropIfExists('stripe_test_checkout_associations');
    }
};
