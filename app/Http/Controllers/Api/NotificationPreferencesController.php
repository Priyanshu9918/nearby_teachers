<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Reporting\BusinessActivityRecorder;
use App\Services\NotificationContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class NotificationPreferencesController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $state = DB::table('notification_states')->where('user_id', $request->user()->id)->first();
        return response()->json(['marketingEmail' => (bool) ($state?->marketing_email ?? false)]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['marketingEmail' => ['required', 'boolean']]);
        self::save((int) $request->user()->id, (bool) $data['marketingEmail']);
        return $this->show($request);
    }

    public static function save(int $userId, bool $enabled): void
    {
        DB::transaction(function () use ($userId, $enabled): void {
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
            abort_if($user === null, 404);
            $old = (bool) DB::table('notification_states')->where('user_id', $userId)->value('marketing_email');
            DB::table('notification_states')->upsert([['user_id' => $userId, 'marketing_email' => $enabled, 'created_at' => now(), 'updated_at' => now()]],
                ['user_id'], ['marketing_email', 'updated_at']);
            if ($old !== $enabled) {
                app(BusinessActivityRecorder::class)->record('notification.preferences_updated', $userId, $userId,
                    before: ['marketing_email' => $old], after: ['marketing_email' => $enabled]);
            }
        });
    }
}
