<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_events', function (Blueprint $table): void {
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('card_events', function (Blueprint $table): void {
            $table->dropIndex(['created_at', 'id']);
        });
    }
};
