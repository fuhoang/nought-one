<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_customers', function (Blueprint $table): void {
            $table->boolean('test_webhook_owned')->default(false);
        });

        Schema::create('stripe_test_webhook_events', function (Blueprint $table): void {
            $table->string('provider_account_id', 100);
            $table->string('provider_event_id', 100);
            $table->char('fingerprint', 64);
            $table->jsonb('facts');
            $table->string('outcome', 24)->default('pending');
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();
            $table->primary(['provider_account_id', 'provider_event_id']);
        });
    }

    public function down(): void
    {
        // Do not discard pending evidence or reclassify webhook-owned records as fixtures.
        if (DB::table('stripe_test_webhook_events')->exists()
            || DB::table('billing_customers')->where('test_webhook_owned', true)->exists()) {
            throw new RuntimeException('Cannot roll back while Stripe test webhook evidence exists.');
        }

        Schema::dropIfExists('stripe_test_webhook_events');
        Schema::table('billing_customers', function (Blueprint $table): void {
            $table->dropColumn('test_webhook_owned');
        });
    }
};
