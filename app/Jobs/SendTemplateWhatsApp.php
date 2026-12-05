<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendTemplateWhatsApp implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    // Ambiguous HTTP submissions must not be retried automatically.
    public int $tries = 1;

    public function __construct(public int $userId, public string $template, public array $parameters)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    public function handle(): void
    {
        // Delivery is held at the owner's request, even for jobs queued earlier.
    }
}
