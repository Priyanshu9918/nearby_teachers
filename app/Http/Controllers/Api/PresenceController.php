<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UserAuthSessions;
use App\Services\Presence\UserPresence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PresenceController extends Controller
{
    public function status(Request $request, int $userId, UserAuthSessions $sessions): JsonResponse
    {
        try {
            $target = DB::table('users')->where('id', $userId)
                ->first(['id', 'account_type', 'is_online', 'suspended_at', 'deactivated_at']);
        } catch (Throwable $error) {
            Log::warning('Authentication session status could not be read.', ['exception' => $error::class]);

            return response()->json(['error' => 'User status is temporarily unavailable.',
                'code' => 'SESSION_STATUS_UNAVAILABLE'], 503)->header('Cache-Control', 'no-store');
        }
        abort_if($target === null || ! in_array($target->account_type, ['teacher', 'institute'], true), 404, 'Provider not found.');

        $isOnline = $sessions->isOnline($target);

        return response()->json(['userId' => (int) $target->id, 'isOnline' => $isOnline,
            'status' => $isOnline ? 'online' : 'offline'])->header('Cache-Control', 'no-store');
    }

    public function __invoke(Request $request, UserPresence $presence): JsonResponse
    {
        $data = $request->validate([
            'deviceId' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,128}$/D'],
            'event' => ['required', 'string', 'in:foreground,activity,heartbeat,background'],
            'userId' => ['prohibited'], 'isActive' => ['prohibited'], 'lastActiveAt' => ['prohibited'],
        ]);

        return response()->json(['isActive' => $presence->update(
            $request->attributes->get('authenticated_user'), $data['deviceId'], $data['event'],
        )])->header('Cache-Control', 'no-store');
    }
}
