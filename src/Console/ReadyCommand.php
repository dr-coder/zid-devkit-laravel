<?php

namespace ZidDevKit\Laravel\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Run the Zid Ready certificate (Zid DevKit) against this app while it and Zid Local are running. */
class ReadyCommand extends Command
{
    protected $signature = 'zid:ready {--port= : Zid Local port} {--lang=en : en|ar}';

    protected $description = 'Zid Ready: install, webhooks, forged requests, duplicates, 429, token refresh, embedding, store isolation, scopes, uninstall';

    public function handle(): int
    {
        $zdk = (new ExecutableFinder)->find('zdk');
        if (! $zdk) {
            $this->components->error('zdk not found. Install Zid DevKit: pipx install zid-devkit');

            return self::FAILURE;
        }
        $cmd = [$zdk, 'ready', base_path(), '--lang', (string) $this->option('lang')];
        if ($this->option('port')) {
            array_push($cmd, '--port', (string) $this->option('port'));
        }
        $p = new Process($cmd, base_path(), null, null, 900);
        $p->run(fn ($type, $out) => $this->output->write($out));

        return $p->getExitCode() === 0 ? self::SUCCESS : self::FAILURE;
    }
}
