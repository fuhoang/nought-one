<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_customers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('provider_account_id', 100);
            $table->string('provider_customer_id', 100);
            $table->unique(['provider_account_id', 'provider_customer_id']);
        });

        Schema::create('billing_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('billing_customer_id')->constrained()->cascadeOnDelete();
            $table->string('provider_subscription_id', 100)->unique();
            $table->string('provider_price_id', 100);
            $table->string('status', 32)->nullable();
            $table->boolean('cancel_at_period_end')->nullable();
            $table->timestampTz('lifecycle_event_at')->nullable();
            $table->index('billing_customer_id');
        });

        Schema::create('billing_periods', function (Blueprint $table): void {
            $table->foreignUuid('billing_subscription_id')->constrained()->cascadeOnDelete();
            $table->string('provider_invoice_id', 100)->primary();
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->boolean('verified_paid');
            $table->boolean('failed_renewal');
            $table->index(['billing_subscription_id', 'starts_at']);
        });

        DB::statement('ALTER TABLE billing_periods ADD CONSTRAINT billing_periods_valid_window CHECK (starts_at < ends_at)');

        Schema::create('billing_events', function (Blueprint $table): void {
            $table->foreignUuid('billing_subscription_id')->constrained()->cascadeOnDelete();
            $table->string('provider_account_id', 100);
            $table->string('provider_event_id', 100);
            $table->string('event_type', 50);
            $table->timestampTz('provider_created_at');
            $table->timestampTz('processed_at');
            $table->string('outcome', 24);
            $table->char('fingerprint', 64);
            $table->primary(['provider_account_id', 'provider_event_id']);
            $table->index('billing_subscription_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_events');
        Schema::dropIfExists('billing_periods');
        Schema::dropIfExists('billing_subscriptions');
        Schema::dropIfExists('billing_customers');
    }
};
