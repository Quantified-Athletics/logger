<?php

namespace App\Sync\Requests;

use App\Sync\Models\PrismProgramComment;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StorePrismCommentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Missing lists become empty ones. A body that arrives as null is the empty string the client sent: the
     * global `ConvertEmptyStringsToNull` middleware turns `''` (and a blank body, after trimming) into null on
     * this route, and Prism's undo of a thumbs-only athlete comment pushes `''` (#183). A missing body stays
     * missing.
     */
    protected function prepareForValidation(): void
    {
        foreach (['upserts', 'removals'] as $key) {
            if ($this->input($key) === null) {
                $this->merge([$key => []]);
            }
        }

        $upserts = $this->input('upserts');
        if (! is_array($upserts)) {
            return;
        }
        foreach ($upserts as $index => $row) {
            if (is_array($row) && array_key_exists('body', $row) && $row['body'] === null) {
                $upserts[$index]['body'] = '';
            }
        }
        $this->merge(['upserts' => $upserts]);
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $max = PrismProgramComment::MAX_BODY_LENGTH;

        return [
            'upserts' => ['present', 'array'],
            'upserts.*.uuid' => ['required', 'string', 'uuid', 'distinct'],
            'upserts.*.workout_uuid' => ['required', 'string', 'uuid'],
            'upserts.*.body' => ['present', 'string', "max:{$max}"],
            'removals' => ['present', 'array'],
            'removals.*.uuid' => ['required', 'string', 'uuid', 'distinct'],
            'device_id' => ['nullable', 'string', 'max:36'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (empty($this->input('upserts', [])) && empty($this->input('removals', []))) {
                $validator->errors()->add('upserts', 'At least one upsert or removal is required.');
            }

            foreach ($this->input('upserts', []) as $index => $row) {
                if (is_array($row) && ($row['body'] ?? null) === '' && ! $this->restoresAnEmptyAthleteComment($row)) {
                    $validator->errors()->add("upserts.{$index}.body", 'The comment body is required.');
                }
            }
        });
    }

    /**
     * Whether an upsert with an empty body is Prism's undo of a thumbs-only athlete comment (#183): the comment
     * exists in this gym, is an athlete's, its stored body is `''`, and the upsert keeps its workout. Anything
     * else with an empty body (a new comment, a coach comment, an edit) is refused.
     *
     * @param  array<string, mixed>  $row
     */
    private function restoresAnEmptyAthleteComment(array $row): bool
    {
        if (! is_string($row['uuid'] ?? null) || ! is_string($row['workout_uuid'] ?? null)) {
            return false;
        }

        $comment = PrismProgramComment::withTrashed()
            ->where('gym_id', (string) $this->route('gym'))
            ->where('uuid', $row['uuid'])
            ->first();

        return $comment !== null
            && $comment->source === PrismProgramComment::SOURCE_ATHLETE
            && $comment->body === ''
            && $comment->workout_uuid === $row['workout_uuid'];
    }
}
