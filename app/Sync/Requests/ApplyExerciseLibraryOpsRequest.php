<?php

namespace App\Sync\Requests;

use App\ExerciseLibrary\ExerciseLibraryChangeSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `POST /api/sync/library/ops`: only a configured editor (`exercise_library.editors`) may send it.
 * The ops themselves are checked by `ExerciseLibraryOpsService`, which refuses them all or none.
 */
class ApplyExerciseLibraryOpsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $email = $this->user()?->email;
        if (! is_string($email) || $email === '') {
            return false;
        }

        $editors = array_map('strtolower', (array) config('exercise_library.editors', []));

        return in_array(strtolower($email), $editors, true);
    }

    /**
     * The JSON body exactly as sent. The global middleware turns `""` into `null` in the request's
     * input, and a `null` in `set` removes a field, so a blank value would erase one instead of being
     * refused. A body that isn't a JSON object validates as empty, and so is refused.
     *
     * @return array<mixed>
     */
    public function validationData(): array
    {
        $body = json_decode($this->getContent(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'source' => ['required', 'string', Rule::in([ExerciseLibraryChangeSource::Prism->value, ExerciseLibraryChangeSource::Athlete->value])],
            'ops' => ['present', 'array', 'list'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'source.required' => 'source must be prism or athlete.',
            'source.in' => 'source must be prism or athlete.',
            'ops.present' => 'ops must be a list of ops.',
            'ops.array' => 'ops must be a list of ops.',
            'ops.list' => 'ops must be a list of ops.',
        ];
    }

    public function changeSource(): ExerciseLibraryChangeSource
    {
        return ExerciseLibraryChangeSource::from($this->validated('source'));
    }

    /**
     * The ops as sent, `null` values in `set` included: a `null` removes a field.
     *
     * @return array{ops: list<mixed>}
     */
    public function opsDocument(): array
    {
        return ['ops' => $this->validated('ops')];
    }
}
