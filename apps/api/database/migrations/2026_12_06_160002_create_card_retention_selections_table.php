<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_retention_selections', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('card_id');
            $table->smallInteger('slot');
            $table->primary(['user_id', 'slot']);
            $table->unique(['user_id', 'card_id']);
            $table->foreign(['user_id', 'card_id'], 'card_retention_owner_fk')
                ->references(['user_id', 'id'])->on('cards')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE card_retention_selections
            ADD CONSTRAINT card_retention_valid_slot CHECK (slot IN (1, 2))');
    }

    public function down(): void
    {
        Schema::dropIfExists('card_retention_selections');
    }
};
