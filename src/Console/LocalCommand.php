<?php

namespace ZidDevKit\Laravel\Console;

use Illuminate\Console\Command;

/** Point this app at Zid Local (the offline Zid from Zid DevKit) — or back at real Zid with --off. */
class LocalCommand extends Command
{
    protected $signature = 'zid:local {--port=4955 : Zid Local port} {--scopes= : Comma-separated scopes (default: what the package uses)} {--off : Remove the overrides and talk to real Zid again}';

    protected $description = 'Develop offline against Zid Local: writes zid-local.json and the .env overrides (no store, domain or tunnel needed)';

    private const OVERRIDES = ['ZID_OAUTH_URL', 'ZID_API_URL', 'ZID_DASHBOARD_URL'];

    public function handle(): int
    {
        $env = new EnvFile($this->laravel->environmentFilePath());
        if ($this->option('off')) {
            $env->remove(self::OVERRIDES);
            $this->components->info('.env now talks to real Zid (oauth.zid.sa / api.zid.sa). Put your real Partner Dashboard keys in .env.');

            return self::SUCCESS;
        }

        $port = (int) $this->option('port');
        $local = "http://localhost:{$port}";
        $env->set(['ZID_OAUTH_URL' => $local, 'ZID_API_URL' => $local.'/v1', 'ZID_DASHBOARD_URL' => $local.'/dashboard'], 'Zid Local (php artisan zid:local --off to go live)');
        foreach (['ZID_CLIENT_ID' => 'local-client-id', 'ZID_CLIENT_SECRET' => 'local-client-secret', 'ZID_APP_ID' => '4820'] as $k => $v) {
            if (($env->get($k) ?? '') === '') {
                $env->set([$k => $v]);
            }
        }
        if (($env->get('ZID_APP_EVENTS_SECRET') ?? '') === '') {
            $env->set(['ZID_APP_EVENTS_SECRET' => \Illuminate\Support\Str::random(48)]);
        }

        $embedded = filter_var($env->get('ZID_EMBEDDED') ?? 'false', FILTER_VALIDATE_BOOLEAN);
        $scopes = $this->option('scopes')
            ? array_values(array_filter(array_map('trim', explode(',', $this->option('scopes')))))
            : array_values(array_filter(['third_store_details_read', 'orders.read', 'third_webhook_read', 'third_webhook_write',
                $embedded ? 'embedded_apps_tokens_write' : null]));
        $base = rtrim((string) config('app.url'), '/').'/'.trim((string) config('zid.prefix', 'zid'), '/');
        $file = base_path('zid-local.json');
        $current = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $config = array_replace_recursive($current, [
            'app' => [
                'app_id' => (int) ($env->get('ZID_APP_ID') ?: 4820),
                'name' => $current['app']['name'] ?? ['ar' => (string) config('app.name'), 'en' => (string) config('app.name')],
                'client_id' => $env->get('ZID_CLIENT_ID'),
                'client_secret' => $env->get('ZID_CLIENT_SECRET'),
                'redirection_url' => $base.'/oauth/redirect',
                'callback_url' => $base.'/oauth/callback',
                'application_url' => $base.'/embedded',
                'embedded' => $embedded,
                'app_events_url' => $base.'/webhooks/app',
                'app_events_headers' => [($env->get('ZID_APP_EVENTS_HEADER') ?: 'X-Zid-App-Secret') => $env->get('ZID_APP_EVENTS_SECRET')],
            ],
            'port' => $port,
        ]);
        $config['app']['scopes'] = $scopes;
        $config['store'] ??= ['id' => 1001, 'title' => 'متجر التجربة', 'language' => 'ar', 'seed' => 'coffee'];
        file_put_contents($file, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        $this->ignore('zid-local.json');

        $this->components->info("zid-local.json written; .env points at Zid Local ({$local}).");
        $this->line('  Start Zid Local in this folder:  <fg=magenta>zdk dev</>   <fg=gray>(pipx install zid-devkit)</>');
        $this->line("  Then install the app on the local store: {$local}/dashboard → Install");
        $this->line('  Go live later:                   <fg=magenta>php artisan zid:local --off</>');
        $this->call('config:clear');

        return self::SUCCESS;
    }

    private function ignore(string $name): void
    {
        $gi = base_path('.gitignore');
        $text = is_file($gi) ? (string) file_get_contents($gi) : '';
        foreach ([$name, 'zid-ready.json', 'zid-ready-report.html', 'zid-review.md'] as $n) {
            if (! preg_match('/^'.preg_quote($n, '/').'$/m', $text)) {
                $text = rtrim($text, "\n")."\n".$n."\n";
            }
        }
        file_put_contents($gi, $text);
    }
}
