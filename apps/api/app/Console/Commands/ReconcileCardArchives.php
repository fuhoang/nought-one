<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\CardAvailability;
use App\Services\Entitlements;
use App\Support\PlanId;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ReconcileCardArchives extends Command
{
    protected $signature = 'cards:reconcile-archives';

    protected $description = 'Archive excess cards for accounts with commercial enforcement enabled';

    public function handle(CardAvailability $availability, Entitlements $entitlements): int
    {
        if (! $entitlements->enforcementEnabled()) {
            $this->info('Commercial enforcement is disabled.');

            return self::SUCCESS;
        }

        $archived = 0;
        $freeLimit = $entitlements->limitsAndCatalogue(PlanId::Free)['non_archived_limit'];
        User::query()->whereHas('cards', fn (Builder $cards): Builder => $cards->whereNull('archived_at'), '>', $freeLimit)
            ->chunkById(100, function (Collection $owners) use ($availability, &$archived): void {
                foreach ($owners as $owner) {
                    $archived += $availability->reconcile($owner);
                }
            });

        $this->info("Archived {$archived} cards.");

        return self::SUCCESS;
    }
}
