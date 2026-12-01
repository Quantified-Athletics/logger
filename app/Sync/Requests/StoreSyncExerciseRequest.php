<?php

namespace App\Sync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /api/sync/exercises`: the athlete's own exercise, by `title` (or `name`) and `canonical_name`.
 * Its facts come as `equipment`, `motion` and `kinds`, in the Cue record shape (#128 S3, M7b): lowercase
 * slugs, the lists flat. Logger holds no registry of their values, so only their shape is checked.
 * `log_type` is optional; today's Athlete still sends it, and it is stored as facts
 * (`ExerciseFactsWriter`).
 */
class StoreSyncExerciseRequest extends FormRequest
{
    private const SLUG = 'regex:/^[a-z0-9][a-z0-9_-]*$/';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'canonical_name' => ['nullable', 'string', 'max:255'],
            'log_type' => ['nullable', 'string', 'max:50'],
            'show_in_feed' => ['nullable', 'boolean'],
            'equipment' => ['nullable', 'array'],
            'equipment.*' => ['string', 'max:50', self::SLUG],
            'motion' => ['nullable', 'string', 'max:50', self::SLUG],
            'kinds' => ['nullable', 'array'],
            'kinds.*' => ['string', 'max:50', self::SLUG],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'equipment.*.regex' => 'Each item of equipment is a lowercase slug, such as "kettlebells".',
            'motion.regex' => 'The motion is a lowercase slug, such as "carry".',
            'kinds.*.regex' => 'Each kind is a lowercase slug, such as "reps_only".',
        ];
    }

    /**
     * The facts the client sent, by column; a fact it didn't send is left out.
     *
     * @return array{equipment?: list<string>|null, motion?: string|null, kinds?: list<string>|null}
     */
    public function facts(): array
    {
        $facts = [];

        foreach (['equipment', 'motion', 'kinds'] as $column) {
            if ($this->exists($column)) {
                $value = $this->validated($column);
                $facts[$column] = is_array($value) ? array_values($value) : $value;
            }
        }

        return $facts;
    }

    public function logType(): ?string
    {
        $logType = $this->validated('log_type');

        return is_string($logType) && $logType !== '' ? $logType : null;
    }
}
