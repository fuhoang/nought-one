<?php

namespace App\Console\Commands;

use App\Models\CardEvent;
use App\Services\CardAnalytics;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CleanupCardEvents extends Command
{
    protected $signature = 'analytics:cleanup {--batch-size=1000} {--max-batches=100} {--dry-run}';

    protected $description = 'Prune expired card events and analytics-only rate-limit data in bounded batches';

    public function handle(): int
    {
        $batch = filter_var($this->option('batch-size'), FILTER_VALIDATE_INT);
        $maximum = filter_var($this->option('max-batches'), FILTER_VALIDATE_INT);
        if (! $batch || $batch < 1 || $batch > 10000 || ! $maximum || $maximum < 1 || $maximum > 1000) {
            $this->error('Batch size must be 1–10000 and max batches 1–1000.');

            return self::FAILURE;
        }
        $cutoff = CardAnalytics::retentionCutoff()->toDateTimeString();
        $events = CardEvent::query()->toBase()->where('created_at', '<', $cutoff);
        $store = config('cache.stores.analytics');
        $cache = DB::connection($store['connection'])->table($store['table'])
            ->where('key', 'like', $store['prefix'].'%')->where('expiration', '<=', now('UTC')->timestamp);
        $this->info('Keeping events from '.$cutoff.' UTC (inclusive).');
        if ($this->option('dry-run')) {
            $this->info('Expired events: '.$events->count().'; expired analytics cache rows: '.$cache->count());

            return self::SUCCESS;
        }
        $complete = $this->prune($events, 'id', ['created_at', 'id'], $batch, $maximum);
        $cacheComplete = $this->prune($cache, 'key', ['expiration', 'key'], $batch, $maximum);
        if (! $complete || ! $cacheComplete) {
            $this->warn('Batch budget reached; expired rows remain. Run again to continue.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function prune(Builder $query, string $key, array $order, int $batch, int $maximum): bool
    {
        for ($i = 0; $i < $maximum; $i++) {
            $selection = clone $query;
            foreach ($order as $column) {
                $selection->orderBy($column);
            }
            $keys = $selection->limit($batch)->pluck($key);
            if ($keys->isEmpty()) {
                return true;
            }
            // Recheck expiry so a concurrently renewed cache entry is preserved.
            (clone $query)->whereIn($key, $keys)->delete();
        }

        return ! (clone $query)->exists();
    }
}
