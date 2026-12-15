<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_checkouts', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('stripe_account');
            $table->string('customer_id')->nullable()->unique();
            $table->uuid('attempt_id')->unique();
            $table->string('price_id');
            $table->string('session_id')->nullable()->unique();
            $table->unsignedBigInteger('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_checkouts');
    }
};
