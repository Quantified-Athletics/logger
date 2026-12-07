<?php

namespace App\Sync\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A gym's exercise families with their limits (#160 decision 4). `caps` and `members` groups from an
 * un-updated Prism are not validated and never read, so its queue never jams on them. A family upsert in the
 * old shape (`cap_count`/`cap_period`, none of the three limit keys) is read as the new limits by
 * `familyUpserts()`.
 */
class StorePrismExerciseLimitsRequest extends FormRequest
{
    private const LIMIT_KEYS = ['weekly_limit', 'program_limit', 'min_weeks_between'];

    private const OLD_PERIOD_LIMIT_KEYS = ['week' => 'weekly_limit', 'program' => 'program_limit'];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'families' => ['present', 'array'],
            'families.upserts' => ['present', 'array'],
            'families.upserts.*.family_id' => ['required', 'string', 'max:255'],
            'families.upserts.*.name' => ['required', 'string', 'max:255'],
            'families.upserts.*.weekly_limit' => ['sometimes', 'nullable', 'integer:strict', 'between:1,99'],
            'families.upserts.*.program_limit' => ['sometimes', 'nullable', 'integer:strict', 'between:1,99'],
            'families.upserts.*.min_weeks_between' => ['sometimes', 'nullable', 'integer:strict', 'between:0,99'],
            'families.upserts.*.cap_count' => ['sometimes', 'nullable', 'integer:strict', 'min:0'],
            'families.upserts.*.cap_period' => ['sometimes', 'nullable', 'in:week,program'],
            'families.removals' => ['present', 'array'],
            'families.removals.*.family_id' => ['required', 'string', 'max:255'],
            'device_id' => ['nullable', 'string', 'max:36'],
        ];
    }

    /**
     * The family upserts, each with its three limits. A family in the old shape converts as the families
     * migration does: a count with period `week` is `weekly_limit`, with `program` `program_limit`, 0 is no
     * limit and a count above 99 is held at 99.
     *
     * @return list<array{family_id: string, name: string, weekly_limit: ?int, program_limit: ?int, min_weeks_between: ?int}>
     */
    public function familyUpserts(): array
    {
        return array_values(array_map(function (array $row): array {
            $family = [
                'family_id' => (string) $row['family_id'],
                'name' => $row['name'],
                'weekly_limit' => $row['weekly_limit'] ?? null,
                'program_limit' => $row['program_limit'] ?? null,
                'min_weeks_between' => $row['min_weeks_between'] ?? null,
            ];

            $oldLimitKey = self::OLD_PERIOD_LIMIT_KEYS[$row['cap_period'] ?? ''] ?? null;
            if ($oldLimitKey !== null && array_intersect(self::LIMIT_KEYS, array_keys($row)) === [] && ($row['cap_count'] ?? 0) > 0) {
                $family[$oldLimitKey] = min((int) $row['cap_count'], 99);
            }

            return $family;
        }, $this->validated('families.upserts')));
    }

    /**
     * @return list<array{family_id: string}>
     */
    public function familyRemovals(): array
    {
        return array_values(array_map(
            fn (array $row): array => ['family_id' => (string) $row['family_id']],
            $this->validated('families.removals'),
        ));
    }
}
