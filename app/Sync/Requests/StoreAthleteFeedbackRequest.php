<?php

namespace App\Sync\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use stdClass;

/**
 * An athlete's feedback on a day's track (`POST /feedback`, #179). Anyone may send it; the device id
 * header is required here rather than in the shared `device-id` middleware. Unknown body keys are ignored.
 */
class StoreAthleteFeedbackRequest extends FormRequest
{
    /** Largest request body accepted, in bytes. */
    public const MAX_BODY_BYTES = 64 * 1024;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * A body over the cap is refused with 413 before anything else is read.
     */
    protected function prepareForValidation(): void
    {
        if (strlen($this->getContent()) > self::MAX_BODY_BYTES) {
            abort(413, 'The feedback may not be larger than 64 KB.');
        }
    }

    /**
     * The body plus the `X-Device-Id` header as `device_id`, so a body key of that name never stands in for it.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return array_merge($this->all(), ['device_id' => $this->header('X-Device-Id')]);
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'device_id' => ['required', 'string', 'min:1', 'max:64'],
            'date' => ['required', 'date_format:Y-m-d'],
            'track' => ['required', 'string', 'max:32'],
            'comment' => ['nullable', 'string', 'max:5000'],
            'reactions' => ['nullable', 'array', 'max:100'],
            'reactions.*' => ['required', 'array'],
            'reactions.*.exerciseName' => ['required', 'string', 'max:255'],
            'reactions.*.originalName' => ['nullable', 'string', 'max:255'],
            'reactions.*.reaction' => ['required', 'string', 'in:up,down'],
            'program_uuid' => ['nullable', 'string', 'max:64'],
            'workout_id' => ['nullable', 'string', 'max:16', 'required_with:program_uuid'],
            'context' => ['nullable', 'array'],
            'athlete_name' => ['nullable', 'string', 'max:60'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'device_id.required' => 'The X-Device-Id header is required.',
            'device_id.max' => 'The X-Device-Id header may not be longer than 64 characters.',
            'reactions.*.reaction.in' => 'A reaction must be "up" or "down".',
            'workout_id.required_with' => 'The workout id is required with a program uuid.',
            'athlete_name.max' => 'The athlete name may not be longer than 60 characters.',
        ];
    }

    /**
     * Checks the decoded-array rules cannot make: that the body is a JSON object, that `reactions` and
     * `context` are objects (not lists), and that every reaction is keyed by a slot index.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $body = $this->rawBody();

                if (! $body instanceof stdClass) {
                    $validator->errors()->add('body', 'The body must be a JSON object.');

                    return;
                }

                foreach (['reactions', 'context'] as $field) {
                    if (isset($body->{$field}) && ! $body->{$field} instanceof stdClass) {
                        $validator->errors()->add($field, "The {$field} must be a JSON object.");
                    }
                }

                if (($body->reactions ?? null) instanceof stdClass) {
                    foreach (array_keys(get_object_vars($body->reactions)) as $slot) {
                        if (preg_match('/^(0|[1-9][0-9]*)$/', (string) $slot) !== 1) {
                            $validator->errors()->add('reactions', 'Reactions must be keyed by slot index.');

                            break;
                        }
                    }
                }
            },
        ];
    }

    /**
     * The body as sent, with JSON objects kept as objects so `{}` survives storage.
     */
    public function rawBody(): mixed
    {
        return json_decode($this->getContent(), false);
    }

    public function deviceId(): string
    {
        return (string) $this->header('X-Device-Id');
    }
}
