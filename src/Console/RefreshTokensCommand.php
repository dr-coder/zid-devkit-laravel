<?php

namespace ZidDevKit\Laravel\Console;

use ZidDevKit\Laravel\Models\ZidStore;
use ZidDevKit\Laravel\ZidOAuth;
use Illuminate\Console\Command;
use Throwable;

/**
 * Proactive refresh — don't wait for 401s. refresh_token lives 1 year and rotates on every refresh;
 * authorization/access tokens live up to 3 years. Schedule daily:
 *   Schedule::command('zid:refresh-tokens')->dailyAt('03:15')->withoutOverlapping();
 */
class RefreshTokensCommand extends Command
{
    protected $signature = 'zid:refresh-tokens {--store= : Only this Zid store_id} {--dry-run}';

    protected $description = 'Refresh Zid tokens that are close to expiry or whose refresh_token is getting old';

    public function handle(ZidOAuth $oauth): int
    {
        $query = ZidStore::active()->where(function ($q) {
            $q->where('expires_at', '<=', now()->addDays(config('zid.refresh_before_days')))
                ->orWhere('refreshed_at', '<=', now()->subDays(config('zid.refresh_token_max_age_days')))
                ->orWhereNull('refreshed_at');
        });

        if ($this->option('store')) {
            $query = ZidStore::active()->where('store_id', $this->option('store'));
        }

        $ok = $failed = 0;
        $query->orderBy('id')->each(function (ZidStore $store) use ($oauth, &$ok, &$failed) {
            if ($this->option('dry-run')) {
                $this->line("would refresh store {$store->store_id}");

                return;
            }
            try {
                $oauth->refresh($store) ? $ok++ : $failed++;
            } catch (Throwable $e) {
                $failed++;
                report($e);
            }
        });

        $this->info("refreshed: {$ok}, needs reauthorization/failed: {$failed}");

        return self::SUCCESS;
    }
}
