<?php

namespace App\Sync\Requests;

use App\Sync\PrismCellCommit;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StorePrismCellsRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare the data for validation.
     *
     * `removals` is optional on the wire so an older client that only knows how
     * to push `cells` (no removals channel) keeps working after this backend
     * ships ahead of the client. A missing array is normalized to [] here.
     *
     * Each entry's optional `commit` (#174) is replaced by its well-formed form or null here, before the
     * rules run, so a missing or malformed commit can never fail the push.
     */
    protected function prepareForValidation(): void
    {
        $cells = $this->input('cells');

        if (is_array($cells)) {
            foreach ($cells as $index => $cell) {
                if (is_array($cell) && array_key_exists('text', $cell) && $cell['text'] === null) {
                    $cells[$index]['text'] = '';
                }
            }
            $this->merge(['cells' => $this->withNormalizedCommits($cells)]);
        }

        $removals = $this->input('removals');

        if ($removals === null) {
            $this->merge(['removals' => []]);
        } elseif (is_array($removals)) {
            $this->merge(['removals' => $this->withNormalizedCommits($removals)]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $entries
     * @return array<array-key, mixed>
     */
    private function withNormalizedCommits(array $entries): array
    {
        foreach ($entries as $index => $entry) {
            if (is_array($entry)) {
                $entries[$index]['commit'] = PrismCellCommit::fromPayload($entry['commit'] ?? null);
            }
        }

        return $entries;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'cells' => ['present', 'array'],
            'cells.*.cell_id' => ['required', 'string', 'max:16'],
            'cells.*.text' => ['present', 'string'],
            'cells.*.workout_uuid' => ['sometimes', 'nullable', 'string', 'uuid'],
            'cells.*.commit' => ['nullable', 'array'],
            'removals' => ['present', 'array'],
            'removals.*.cell_id' => ['required', 'string', 'max:16'],
            'removals.*.commit' => ['nullable', 'array'],
            'device_id' => ['nullable', 'string', 'max:36'],
        ];
    }

    /**
     * A payload with neither cells nor removals is a no-op and rejected, matching
     * the prior `cells` required|min:1 contract for the common upsert path.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $cells = $this->input('cells', []);
            $removals = $this->input('removals', []);

            if (empty($cells) && empty($removals)) {
                $validator->errors()->add('cells', 'At least one cell or removal is required.');
            }
        });
    }
}
