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
            DB::transaction(function () use ($userId, $authVersion, $tokenHash, $expiresAt): void {
                DB::table('user_auth_sessions')->insertOrIgnore([
                    'user_id' => $userId,
                    'auth_version' => $authVersion,
                    'token_hash' => $tokenHash,
                    'expires_at' => $expiresAt,
                    'created_at' => now(),
                ]);

                DB::table('users')->where('id', $userId)->where('auth_version', $authVersion)
                    ->whereNull('suspended_at')->whereNull('deactivated_at')->where('is_online', false)
                    ->update(['is_online' => true]);
            });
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

        return $this->activeUserIds([(int) $user->id]) !== [];
    }

    /** @return list<int> */
    public function activeUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('users as u')->whereIn('u.id', array_values(array_unique($userIds)))
            ->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('user_auth_sessions as sessions')
                ->whereColumn('sessions.user_id', 'u.id')
                ->whereColumn('sessions.auth_version', 'u.auth_version')
                ->where('sessions.expires_at', '>', now()->timestamp))
            ->pluck('u.id')->map(static fn ($id) => (int) $id)->all();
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

    /** @return array{online: int, offline: int} */
    public function syncOnlineStatuses(int $now, int $batchSize, int $maxBatches): array
    {
        $online = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $userIds = DB::table('users')->where('is_online', false)
                ->whereNull('suspended_at')->whereNull('deactivated_at')
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('user_auth_sessions as sessions')
                    ->whereColumn('sessions.user_id', 'users.id')
                    ->whereColumn('sessions.auth_version', 'users.auth_version')
                    ->where('sessions.expires_at', '>', $now))
                ->orderBy('id')->limit($batchSize)->pluck('id')->all();

            if ($userIds === []) {
                break;
            }

            $online += DB::table('users')->whereIn('id', $userIds)->where('is_online', false)
                ->whereNull('suspended_at')->whereNull('deactivated_at')
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('user_auth_sessions as sessions')
                    ->whereColumn('sessions.user_id', 'users.id')
                    ->whereColumn('sessions.auth_version', 'users.auth_version')
                    ->where('sessions.expires_at', '>', $now))
                ->update(['is_online' => true]);
            if (count($userIds) < $batchSize) {
                break;
            }
        }

        $offline = 0;
        for ($batch = 0; $batch < $maxBatches; $batch++) {
            $userIds = DB::table('users')->where('is_online', true)
                ->where(function ($query) use ($now): void {
                    $query->whereNotNull('suspended_at')->orWhereNotNull('deactivated_at')
                        ->orWhereNotExists(fn ($sessions) => $sessions->selectRaw('1')->from('user_auth_sessions as sessions')
                            ->whereColumn('sessions.user_id', 'users.id')
                            ->whereColumn('sessions.auth_version', 'users.auth_version')
                            ->where('sessions.expires_at', '>', $now));
                })
                ->orderBy('id')->limit($batchSize)->pluck('id')->all();

            if ($userIds === []) {
                break;
            }

            $offline += DB::table('users')->whereIn('id', $userIds)->where('is_online', true)
                ->where(function ($query) use ($now): void {
                    $query->whereNotNull('suspended_at')->orWhereNotNull('deactivated_at')
                        ->orWhereNotExists(fn ($sessions) => $sessions->selectRaw('1')->from('user_auth_sessions as sessions')
                            ->whereColumn('sessions.user_id', 'users.id')
                            ->whereColumn('sessions.auth_version', 'users.auth_version')
                            ->where('sessions.expires_at', '>', $now));
                })
                ->update(['is_online' => false]);
            if (count($userIds) < $batchSize) {
                break;
            }
        }

        return compact('online', 'offline');
    }
}
