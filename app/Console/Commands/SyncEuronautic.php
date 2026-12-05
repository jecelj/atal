<?php

namespace App\Console\Commands;

use App\Services\EuronauticCharter;
use Illuminate\Console\Command;
use RuntimeException;

class SyncEuronautic extends Command
{
    protected $signature = 'euronautic:sync {part : catalog or availability}';
    protected $description = 'Import the Euronautic charter catalog or availability for the Atal.at pilot';

    public function handle(EuronauticCharter $euronautic): int
    {
        $part = $this->argument('part');
        if (!in_array($part, ['catalog', 'availability'], true)) {
            $this->error('Choose catalog or availability.');

            return self::INVALID;
        }

        try {
            $count = $euronautic->sync($part);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info("Euronautic {$part}: {$count} records.");

        return self::SUCCESS;
    }
}
