<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RefreshSiteFaviconJob;
use App\Services\SiteFaviconService;
use Illuminate\Console\Command;

class RefreshFaviconsCommand extends Command
{
    protected $signature = 'lifna:refresh-favicons';

    protected $description = 'Fetch the icons of live sites that are new, were deployed or moved, or were last checked a day ago';

    public function handle(SiteFaviconService $favicons): int
    {
        $due = $favicons->due();
        foreach ($due as $site) {
            RefreshSiteFaviconJob::dispatch($site->id);
        }
        $this->info("Queued {$due->count()} icon check(s).");

        return self::SUCCESS;
    }
}
