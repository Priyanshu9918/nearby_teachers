<?php

namespace App\Services\Presence;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class UserPresence
{
    public function __construct(private readonly PresenceStore $store) {}

    public function update(object $user, string $deviceId, string $event): bool
    {
        abort_unless(config('presence.enabled'), response()->json([
            'error' => 'Presence is temporarily unavailable.', 'code' => 'PRESENCE_UNAVAILABLE',
        ], 503));
        try {
            [$code, $active] = $this->store->update((int) $user->id, (int) ($user->auth_version ?? 0), $deviceId, $event, now()->timestamp);
        } catch (Throwable $error) {
            $this->unavailable($error);
            abort(response()->json(['error' => 'Presence is temporarily unavailable.', 'code' => 'PRESENCE_UNAVAILABLE'], 503));
        }
        abort_if($code === 3, response()->json([
            'error' => 'Invalid or expired session.', 'code' => 'PRESENCE_SESSION_INVALID',
        ], 403));
        abort_if($code === 1, response()->json([
            'error' => 'Send foreground before activity or heartbeat.', 'code' => 'PRESENCE_FOREGROUND_REQUIRED',
        ], 409));
        abort_if($code === 2, response()->json([
            'error' => 'Too many foreground devices. Send background on an unused device or wait for its heartbeat to expire.',
            'code' => 'PRESENCE_DEVICE_LIMIT',
        ], 429));

        return (bool) $active;
    }

    /** Decorates existing ordered results; presence never changes inclusion or rank. */
    public function decorate(array|Collection $rows): array|Collection
    {
        $ids = [];
        foreach ($rows as $row) {
            $row->isOnline = false;
            $row->isActive = false;
            $ids[] = (int) $row->user_id;
        }
        if ($ids === []) {
            return $rows;
        }
        $active = [];
        try {
            $active = DB::table('users')->whereIn('id', array_values(array_unique($ids)))
                ->where('is_online', true)->whereNull('suspended_at')->whereNull('deactivated_at')
                ->pluck('id')->map(static fn ($id) => (int) $id)->flip()->all();
        } catch (Throwable $error) {
            // An optional status outage must not fail discovery or claim users active.
            $this->unavailable($error);

            return $rows;
        }
        foreach ($rows as $row) {
            $online = $active[(int) $row->user_id] ?? false;
            $row->isOnline = $online;
            $row->isActive = $online;
        }

        return $rows;
    }

    private function unavailable(Throwable $error): void
    {
        // Do not log raw database exception messages, identifiers or credentials.
        Log::warning('User online status is unavailable.', ['exception' => $error::class]);
    }
}
