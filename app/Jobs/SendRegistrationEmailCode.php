<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use App\Services\NearbyTeacherEmails;

final class SendRegistrationEmailCode implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 30;

    public function __construct(public int $challengeId, public string $code)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(): void
    {
        $challenge = DB::table('registration_email_verifications')->where('id', $this->challengeId)
            ->whereNull('consumed_at')->whereNull('verified_at')->where('expires_at', '>', now())->first();
        if ($challenge === null) {
            return;
        }
        app(NearbyTeacherEmails::class)->sendLoginCodeNow($challenge->email, $this->code);
    }
}
