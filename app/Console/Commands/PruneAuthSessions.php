<?php

namespace App\Console\Commands;

use App\Services\UserAuthSessions;
use Illuminate\Console\Command;

final class PruneAuthSessions extends Command
{
    protected $signature = 'auth-sessions:prune {--batch=1000} {--batches=10}';

    protected $description = 'Delete expired sessions and synchronize user online status in bounded batches';

    public function handle(UserAuthSessions $sessions): int
    {
        foreach (['batch' => 5000, 'batches' => 100] as $option => $maximum) {
            $value = (string) $this->option($option);
            if (! ctype_digit($value) || (int) $value < 1 || (int) $value > $maximum) {
                $this->components->error("--{$option} must be between 1 and {$maximum}.");

                return self::INVALID;
            }
        }

        $now = now()->timestamp;
        $deleted = $sessions->prune($now, (int) $this->option('batch'), (int) $this->option('batches'));
        $statusChanges = $sessions->syncOnlineStatuses(
            $now,
            (int) $this->option('batch'),
            (int) $this->option('batches'),
        );
        $this->components->info("Removed {$deleted} expired authentication sessions; marked {$statusChanges['online']} users online and {$statusChanges['offline']} users offline.");

        return self::SUCCESS;
    }
}
