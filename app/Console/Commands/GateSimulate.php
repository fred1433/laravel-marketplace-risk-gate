<?php

namespace App\Console\Commands;

use App\Gate\SampleDataset;
use App\Gate\Simulator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Dry run of the checked-out code on the fictional dataset, in a throwaway
 * in-memory database. gate:check calls it once for the base and once for the
 * proposed code.
 */
class GateSimulate extends Command
{
    protected $signature = 'gate:simulate {--dataset= : Dataset path} {--out= : Where to write the JSON output}';

    protected $description = 'Dry run of the business code on the fictional dataset (no network, no credentials)';

    public function handle(): int
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);

        $dataset = SampleDataset::load($this->option('dataset') ?: SampleDataset::defaultPath());
        $json = json_encode((new Simulator)->run($dataset), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if ($out = $this->option('out')) {
            file_put_contents($out, $json);
        } else {
            $this->line($json);
        }

        return self::SUCCESS;
    }
}
