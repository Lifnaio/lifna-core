<?php

declare(strict_types=1);

namespace App\Console\Commands\Demo;

use App\Services\Demo\DemoMode;
use Illuminate\Console\Command;

class DemoResetCommand extends Command
{
    protected $signature = 'lifna:demo:reset
        {--force : Skip the typed confirmation (for scripts). Still refuses outside demo mode and in production}';

    protected $description = 'Wipe a demo install back to fresh demonstration data. Deletes everything testers changed. Never runs in production';

    public function handle(): int
    {
        $refusal = DemoMode::refusal();
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $host = (string) (parse_url(config()->string('app.url'), PHP_URL_HOST) ?: config()->string('app.url'));
        $this->warn("This deletes every account, site and change on {$host} and starts again from the demo data.");

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error('Run this in a terminal to confirm, or pass --force.');

                return self::FAILURE;
            }
            $answer = $this->ask("Type {$host} to confirm");
            if (! is_string($answer) || trim($answer) !== $host) {
                $this->info('Nothing changed.');

                return self::FAILURE;
            }
        }

        $this->call('migrate:fresh', ['--force' => true]);
        $this->call('cache:clear');

        return $this->call('lifna:demo:seed');
    }
}
