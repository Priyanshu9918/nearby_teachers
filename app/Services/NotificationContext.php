<?php

namespace App\Services;

use App\Reporting\BusinessActivityRecorder;
use Illuminate\Support\Facades\DB;

final class NotificationContext
{
    public function activity(int $userId): void
    {
        DB::table('notification_states')->upsert([
            ['user_id' => $userId, 'last_active_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ], ['user_id'], ['last_active_at', 'updated_at']);
    }

    public function search(int $userId, ?int $subjectId, int $count, ?float $latitude, ?float $longitude, ?float $radius): void
    {
        DB::transaction(function () use ($userId, $subjectId, $count, $latitude, $longitude, $radius): void {
            DB::table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
            DB::table('notification_states')->upsert([[
                'user_id' => $userId, 'subject_id' => $subjectId, 'result_count' => max(0, $count),
                'latitude' => $latitude, 'longitude' => $longitude, 'radius_km' => $radius,
                'last_search_at' => now(), 'last_active_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]], ['user_id'], ['subject_id', 'result_count', 'latitude', 'longitude', 'radius_km', 'last_search_at', 'last_active_at', 'updated_at']);
            app(BusinessActivityRecorder::class)->record('notification.search_saved', $userId, $userId,
                after: ['subject_id' => $subjectId, 'result_count' => max(0, $count), 'has_coordinates' => $latitude !== null && $longitude !== null]);
        });
        if ($count < 3) {
            $subject = $subjectId ? DB::table('subjects')->where('id', $subjectId)->value('name') : 'tuition';
            app(TemplatePush::class)->send($userId, 'C05-N', 'Know a good '.$subject.' teacher?',
                "Invite your teacher to Nearby Teacher. It's free for them to join.", 'invite_teacher',
                ['subject_id' => $subjectId ?? ''], 'C05:'.$userId.':'.now()->format('Y-m-d'));
        }
    }

    public function conversation(int $id): array
    {
        $row = DB::table('conversations as c')->leftJoin('subjects as s', 's.id', '=', 'c.subject_id')
            ->where('c.id', $id)->first(['s.name', 'c.enquiry_area']);
        return ['subject' => $row?->name ?: 'tuition', 'area' => $row?->enquiry_area ?: 'your area'];
    }
}
