<?php

namespace App\Sync\Controllers;

use App\Models\User;
use App\Sync\Actions\StoreAthleteFeedbackAction;
use App\Sync\Requests\StoreAthleteFeedbackRequest;
use Illuminate\Http\JsonResponse;
use stdClass;

class AthleteFeedbackController
{
    public function __construct(private StoreAthleteFeedbackAction $storeFeedback) {}

    /**
     * `POST /feedback` (#179). Answers `saved`, or `deleted` for an empty send.
     */
    public function store(StoreAthleteFeedbackRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $body = $request->rawBody();

        $status = $this->storeFeedback->execute($request->deviceId(), $this->sender($request)?->id, [
            'date' => $validated['date'],
            'track' => $validated['track'],
            'comment' => $validated['comment'] ?? null,
            'reactions' => $this->objectOrNull($body->reactions ?? null),
            'program_uuid' => $validated['program_uuid'] ?? null,
            'workout_id' => $validated['workout_id'] ?? null,
            'context' => $this->objectOrNull($body->context ?? null),
            'athlete_name' => $validated['athlete_name'] ?? null,
        ]);

        return response()->json(['status' => $status]);
    }

    /**
     * The user a full-access bearer token names, read opportunistically: a bad, missing or narrow token is anonymous.
     */
    private function sender(StoreAthleteFeedbackRequest $request): ?User
    {
        $user = $request->user('sanctum');

        if (! $user instanceof User) {
            return null;
        }

        $token = $user->currentAccessToken();

        return $token !== null && $token->can('*') ? $user : null;
    }

    private function objectOrNull(mixed $value): ?stdClass
    {
        return $value instanceof stdClass ? $value : null;
    }
}
