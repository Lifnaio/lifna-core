<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Services\EnvironmentMoveService;
use Illuminate\Console\Command;

class MoveEnvironmentCommand extends Command
{
    protected $signature = 'lifna:env-move {site : Site slug} {env : Environment slug} {server : Slug of the Pod to move it to}
        {--force : Skip the confirmation, and allow a Pod whose role is for another kind of environment}
        {--queue : Run the move on the queue instead of in this process}';

    protected $description = 'Move an environment to another Pod, keeping its database and files';

    public function handle(EnvironmentMoveService $moves): int
    {
        $env = Environment::whereHas('site', fn ($q) => $q->where('slug', $this->argument('site')))
            ->where('slug', $this->argument('env'))
            ->first();
        $target = Server::where('slug', $this->argument('server'))->first();
        if (! $env instanceof Environment || ! $target instanceof Server) {
            $this->error('Unknown site, environment or server.');

            return self::FAILURE;
        }
        $force = (bool) $this->option('force');
        if (($refusal = $moves->refusal($env, $target, $force)) !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $name = "{$this->argument('site')}/{$env->slug}";
        if (! $force && ! $this->confirm("Move {$name} from {$env->server?->slug} to {$target->slug}? It goes into maintenance mode while its data is copied.")) {
            return self::FAILURE;
        }

        if ($this->option('queue')) {
            $action = $moves->queue($env, $target, null, $force);
            $this->info("Queued as action #{$action->id}.");

            return self::SUCCESS;
        }

        $this->info("Moving {$name} to {$target->slug}...");
        $moved = $moves->move($env, $target, force: $force);
        $message = Action::where('environment_id', $env->id)->where('type', 'move')->latest('id')->value('message');
        $message = is_string($message) ? $message : '';
        $moved ? $this->info($message) : $this->error($message);

        return $moved ? self::SUCCESS : self::FAILURE;
    }
}
