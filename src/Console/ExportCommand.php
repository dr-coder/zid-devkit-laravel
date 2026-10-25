<?php

namespace ZidDevKit\Laravel\Console;

use Illuminate\Console\Command;
use ZidDevKit\Laravel\Zid;

/** PDPL data portability from the command line: the same JSON bundle the merchant downloads from the embedded page. */
class ExportCommand extends Command
{
    protected $signature = 'zid:export {store : Zid store id} {--output= : Write to this file instead of stdout}';

    protected $description = 'Export what the app holds about a store (no tokens or credentials) as JSON, plus your store.export listeners\' data';

    public function handle(Zid $zid): int
    {
        $bundle = $zid->exportStore((int) $this->argument('store'));
        if ($bundle === null) {
            $this->components->error('Unknown store '.$this->argument('store'));

            return self::FAILURE;
        }
        $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($file = $this->option('output')) {
            file_put_contents($file, $json.PHP_EOL);
            $this->components->info("Written to {$file}");
        } else {
            $this->line($json);
        }

        return self::SUCCESS;
    }
}
