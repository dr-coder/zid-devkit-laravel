<?php

namespace ZidDevKit\Laravel\Console;

use Illuminate\Console\Command;
use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\Zid;

/**
 * Give every installed store a new webhook Basic Auth password and re-register its webhooks with it.
 * The previous password keeps working for zid.webhook_rotation_grace_hours, so nothing in flight is rejected.
 */
class RotateWebhooksCommand extends Command
{
    protected $signature = 'zid:rotate-webhooks {--store=* : Only these Zid store ids} {--grace= : Hours the previous password stays valid} {--dry-run}';

    protected $description = 'Rotate the per-store webhook passwords and re-register the store webhooks (zero downtime)';

    public function handle(Zid $zid): int
    {
        $ids = array_map('intval', (array) $this->option('store')) ?: null;
        if ($this->option('dry-run')) {
            $q = ZidStore::active()->whereNotNull('webhook_username');
            $ids && $q->whereIn('store_id', $ids);
            $this->line('would rotate: '.($q->pluck('store_id')->implode(', ') ?: 'no stores'));

            return self::SUCCESS;
        }
        $out = $zid->rotateWebhookCredentials($ids, $this->option('grace') !== null ? (float) $this->option('grace') : null);
        foreach ($out['skipped'] as $s) {
            $this->components->warn("store {$s['store_id']} skipped: {$s['reason']}");
        }
        foreach ($out['failed'] as $f) {
            $this->components->error("store {$f['store_id']} failed (old password restored): {$f['error']}");
        }
        $this->components->info(count($out['rotated']).' store(s) rotated, '.count($out['skipped']).' skipped, '.count($out['failed']).' failed');

        return $out['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
