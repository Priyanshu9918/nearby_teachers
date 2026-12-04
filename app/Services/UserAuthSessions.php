<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class UserAuthSessions
{
    public function register(int $userId, int $authVersion, string $tokenHash, int $expiresAt): void
    {
        try {
            if (DB::table('user_auth_sessions')->where('token_hash', $tokenHash)->exists()) {
                return;
            }
            DB::table('user_auth_sessions')->insertOrIgnore([
                'user_id' => $userId,
                'auth_version' => $authVersion,
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'created_at' => now(),
            ]);
        } catch (Throwable $error) {
            // Session visibility is best-effort and must not break login or normal API requests.
            Log::warning('Authentication session status could not be recorded.', ['exception' => $error::class]);
        }
    }

    public function isOnline(object $user): bool
    {
        if (($user->suspended_at ?? null) !== null || ($user->deactivated_at ?? null) !== null) {
            return false;
        }

        return DB::table('user_auth_sessions')->where('user_id', $user->id)
            ->where('auth_version', (int) ($user->auth_version ?? 0))
            ->where('expires_at', '>', now()->timestamp)->exists();
    }

    public function prune(int $now, int $batchSize, int $maxBatches): int
    {
        $total = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $deleted = DB::table('user_auth_sessions')->where('expires_at', '<=', $now)
                ->orderBy('expires_at')->orderBy('id')->limit($batchSize)->delete();
            $total += $deleted;
            if ($deleted < $batchSize) {
                break;
            }
        }

        return $total;
    }
}
