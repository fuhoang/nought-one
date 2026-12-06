<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cards', function (Blueprint $table): void {
            $table->timestampTz('archived_at')->nullable();
            $table->unique(['user_id', 'id'], 'cards_owner_id_unique');
        });
        DB::statement('CREATE INDEX cards_active_retention_index
            ON cards (user_id, is_published DESC, created_at, id) WHERE archived_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX cards_active_retention_index');
        Schema::table('cards', function (Blueprint $table): void {
            $table->dropUnique('cards_owner_id_unique');
            $table->dropColumn('archived_at');
        });
    }
};
