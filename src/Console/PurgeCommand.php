<?php

namespace ZidDevKit\Laravel\Console;

use Illuminate\Console\Command;
use ZidDevKit\Laravel\Events\ZidEvent;
use ZidDevKit\Laravel\Models\ZidError;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Models\ZidWebhookEvent;

/**
 * PDPL: delete what the app holds about stores uninstalled more than zid.retention_days ago.
 * Listeners of 'store.purge' run first (Zid::on('store.purge', …)) — delete your own rows for that store there.
 */
class PurgeCommand extends Command
{
    protected $signature = 'zid:purge {--days= : Override zid.retention_days} {--dry-run}';

    protected $description = 'Delete data of stores that uninstalled the app longer ago than the retention period (PDPL)';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('zid.retention_days', 30));
        $stores = ZidStore::where('status', 'uninstalled')->whereNotNull('uninstalled_at')
            ->where('uninstalled_at', '<', now()->subDays($days))->get();
        foreach ($stores as $store) {
            $this->line(($this->option('dry-run') ? 'would purge' : 'purging')." store {$store->store_id} (uninstalled {$store->uninstalled_at})");
            if ($this->option('dry-run')) {
                continue;
            }
            try {
                ZidEvent::fire('maintenance', 'store.purge', $store, ['store_id' => $store->store_id]);
                ZidWebhookEvent::where('store_id', $store->store_id)->delete();
                ZidError::where('store_id', $store->store_id)->delete();
                $store->delete();
            } catch (\Throwable $e) {
                report($e);
                app(\ZidDevKit\Laravel\Zid::class)->recordError('purge', $store->store_id, null, null, null, $e);
            }
        }
        $this->components->info("{$stores->count()} store(s) past the {$days}-day retention period".($this->option('dry-run') ? ' (dry run)' : ' purged'));

        return self::SUCCESS;
    }
}
