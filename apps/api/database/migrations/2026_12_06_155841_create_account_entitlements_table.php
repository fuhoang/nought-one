<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_entitlements', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->timestampTz('coverage_starts_at', 6)->nullable();
            $table->timestampTz('paid_through_at', 6)->nullable();
            $table->timestampTz('failed_renewal_at', 6)->nullable();
            $table->timestampTz('grace_until_at', 6)->nullable();
            $table->timestampTz('suspended_at', 6)->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampTz('transition_starts_at', 6)->nullable();
            $table->timestampTz('transition_expires_at', 6)->nullable();
            $table->timestampsTz(6);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE account_entitlements
            ADD CONSTRAINT account_entitlements_coverage_window CHECK (
                (coverage_starts_at IS NULL AND paid_through_at IS NULL)
                OR (coverage_starts_at IS NOT NULL AND paid_through_at IS NOT NULL
                    AND coverage_starts_at < paid_through_at)
            ),
            ADD CONSTRAINT account_entitlements_grace_window CHECK (
                (failed_renewal_at IS NULL AND grace_until_at IS NULL)
                OR (paid_through_at IS NOT NULL AND failed_renewal_at IS NOT NULL AND grace_until_at IS NOT NULL
                    AND failed_renewal_at = paid_through_at
                    AND grace_until_at = failed_renewal_at + INTERVAL '168 hours')
            ),
            ADD CONSTRAINT account_entitlements_transition_window CHECK (
                (transition_starts_at IS NULL AND transition_expires_at IS NULL)
                OR (transition_starts_at IS NOT NULL AND transition_expires_at IS NOT NULL
                    AND transition_starts_at < transition_expires_at)
            )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('account_entitlements');
    }
};
