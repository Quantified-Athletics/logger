<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * One-time creation of athlete comments (#181): every feedback row with trimmed text, a gym and a workout gets
 * the Prism comment a feedback send now keeps. A key whose athlete comment already exists is left alone, so it
 * is safe to run twice. The rule and the uuid namespace are inlined so this still runs if the app's
 * `SyncAthleteFeedbackCommentAction` changes; the namespace must equal `athlete_feedback.comment_uuid_namespace`.
 *
 * Additive only: it inserts rows and never changes or deletes one; `down()` leaves them.
 */
return new class extends Migration
{
    private const NAMESPACE = '0e3b37c0-59e5-4722-bb34-85cfa7c5b236';

    public function up(): void
    {
        DB::table('athlete_feedback')
            ->whereNotNull('comment')
            ->whereNotNull('gym_id')
            ->whereNotNull('workout_uuid')
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $this->createComment($row);
                }
            });
    }

    public function down(): void
    {
        //
    }

    private function createComment(object $row): void
    {
        $body = trim((string) $row->comment);
        if ($body === '') {
            return;
        }

        $date = Carbon::parse($row->date)->format('Y-m-d');
        $uuid = Uuid::uuid5(self::NAMESPACE, "athlete-feedback:{$row->device_id}:{$date}:{$row->track}")->toString();

        $exists = DB::table('prism_program_comments')
            ->where('uuid', $uuid)
            ->where('source', 'athlete')
            ->exists();
        if ($exists) {
            return;
        }

        $now = Carbon::now();
        DB::table('prism_program_comments')->insert([
            'gym_id' => $row->gym_id,
            'program_uuid' => $row->program_uuid,
            'uuid' => $uuid,
            'workout_uuid' => $row->workout_uuid,
            'body' => $body,
            'author_user_id' => $row->user_id,
            'device_id' => strlen($row->device_id) <= 36 ? $row->device_id : null,
            'source' => 'athlete',
            'removed_by_user_id' => null,
            'deleted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
