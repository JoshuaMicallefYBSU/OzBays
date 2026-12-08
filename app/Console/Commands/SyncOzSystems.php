<?php

namespace App\Console\Commands;

use App\Services\OzSystems\Members;
use App\Services\OzSystems\OzSystemsClient;
use Illuminate\Console\Command;
use RuntimeException;

class SyncOzSystems extends Command
{
    protected $signature = 'ozsystems:sync {--force : Allow removing a lot of people at once}';

    protected $description = 'Refresh the temporary copy of accounts from OzSystems';

    public function handle(Members $members): int
    {
        if (! OzSystemsClient::connected()) {
            $this->error('OzSystems is not set up here (OZSYSTEMS_* in .env).');

            return self::FAILURE;
        }

        try {
            $result = $members->refresh((bool) $this->option('force'));
        } catch (RuntimeException $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($result === null) {
            $this->info('A sync is already running.');

            return self::SUCCESS;
        }

        $this->info("{$result['accounts']} accounts up to date, {$result['removed']} removed.");

        return self::SUCCESS;
    }
}
