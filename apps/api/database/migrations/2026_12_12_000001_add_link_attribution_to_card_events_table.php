<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_events', function (Blueprint $table) {
            // Keep attribution until normal event pruning, even when a link is deleted.
            $table->uuid('card_link_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('card_events', function (Blueprint $table) {
            $table->dropColumn('card_link_id');
        });
    }
};
