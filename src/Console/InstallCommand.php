<?php

namespace ZidDevKit\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

class InstallCommand extends Command
{
    protected $signature = 'zid:install {--embedded : The app opens inside the merchant dashboard (iframe)} {--no-migrate : Skip php artisan migrate}';

    protected $description = 'Add Zid to this Laravel app: .env keys, migrations, and the URLs to paste into the Partner Dashboard';

    public function handle(): int
    {
        $this->line('');
        $this->line('  <fg=magenta;options=bold>Zid DevKit</> · <options=bold>zid-devkit/laravel</> <fg=gray>(unofficial)</>');
        $this->line('');

        $env = new EnvFile($this->laravel->environmentFilePath());
        $added = $env->addMissing([
            'ZID_CLIENT_ID' => '',
            'ZID_CLIENT_SECRET' => '',
            'ZID_APP_ID' => '',
            'ZID_EMBEDDED' => $this->option('embedded') ? 'true' : 'false',
            'ZID_APP_EVENTS_HEADER' => 'X-Zid-App-Secret',
            'ZID_APP_EVENTS_SECRET' => Str::random(48),
            'ZID_STORE_WEBHOOKS' => 'order.create,order.status.update',
            'ZID_SUPPORT_URL' => '',
        ], 'Zid (partner.zid.sa → My Apps → your app)');
        $this->components->info($added ? '.env: added '.implode(', ', $added) : '.env: Zid keys already there');
        $adminHint = 'Owner console /zid/admin and /zid/health (both 404 while empty). Use a long random value: openssl rand -hex 32';
        $env->addCommented('ZID_ADMIN_TOKEN', $adminHint);

        $example = new EnvFile(base_path('.env.example'));
        if ($example->exists()) {
            $example->addMissing(array_fill_keys(['ZID_CLIENT_ID', 'ZID_CLIENT_SECRET', 'ZID_APP_ID', 'ZID_EMBEDDED',
                'ZID_APP_EVENTS_HEADER', 'ZID_APP_EVENTS_SECRET', 'ZID_STORE_WEBHOOKS', 'ZID_SUPPORT_URL'], ''), 'Zid');
            $example->addCommented('ZID_ADMIN_TOKEN', $adminHint);
        }

        if (! $this->option('no-migrate')) {
            $this->call('migrate', ['--force' => true]);
        }

        $base = rtrim((string) config('app.url'), '/').'/'.trim((string) config('zid.prefix', 'zid'), '/');
        $this->line('');
        $this->line('  <options=bold>Partner Dashboard → your app</>');
        $this->table(['Field', 'Value'], array_values(array_filter([
            ['Redirection URL', $base.'/oauth/redirect'],
            ['Callback URL', $base.'/oauth/callback'],
            $this->option('embedded') || config('zid.embedded') ? ['Application URL', $base.'/embedded'] : null,
            ['Webhooks (App Market events)', $base.'/webhooks/app'],
            ['Webhook custom header', (config('zid.app_events_header') ?: 'X-Zid-App-Secret').': <value of ZID_APP_EVENTS_SECRET in .env>'],
        ])));

        if (config('queue.default') === 'sync') {
            $this->components->warn('QUEUE_CONNECTION=sync: webhooks are processed inside the request. Use database or redis + php artisan queue:work in production.');
        }
        $this->line('  Next:');
        $this->line('   1. Fill ZID_CLIENT_ID / ZID_CLIENT_SECRET / ZID_APP_ID (or develop offline first: <fg=magenta>php artisan zid:local</>)');
        $this->line("   2. Listen to events, e.g. in AppServiceProvider::boot():");
        $this->line("      <fg=gray>Zid::on('order.create', fn (ZidEvent \$e) => \$e->client()->get(\"/managers/store/orders/{\$e->id()}/view\"));</>");
        $this->line('   3. Check it like Zid\'s reviewers would: <fg=magenta>php artisan zid:ready</>');
        $this->line('');

        return self::SUCCESS;
    }
}
