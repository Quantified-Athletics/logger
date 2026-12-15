<?php

namespace App\Sync\Actions;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * On a successful sync sign-in or registration (#179): the feedback a device sent anonymously becomes the signed-in
 * user's. Only that device's rows with no user are linked; a device id that is not a UUID (the Google flow's
 * `athlete-pwa` default) links nothing. That device's athlete comments with no author get the user as author in
 * the same transaction (#181). A failure is reported, never thrown, so a sign-in never fails because of it.
 */
class LinkDeviceFeedbackAction
{
    public function execute(User $user, string $deviceId): void
    {
        if (! Str::isUuid($deviceId)) {
            return;
        }

        try {
            DB::transaction(fn () => $this->link($user, $deviceId));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function link(User $user, string $deviceId): void
    {
        AthleteFeedback::query()
            ->where('device_id', $deviceId)
            ->whereNull('user_id')
            ->update(['user_id' => $user->id]);

        PrismProgramComment::withTrashed()
            ->where('device_id', $deviceId)
            ->where('source', PrismProgramComment::SOURCE_ATHLETE)
            ->whereNull('author_user_id')
            ->update(['author_user_id' => $user->id]);
    }
}
