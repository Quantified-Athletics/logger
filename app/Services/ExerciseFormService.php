<?php

namespace App\Services;

use App\ExerciseLibrary\EquipmentChoices;
use App\ExerciseLibrary\ExerciseLibraryEditors;
use App\ExerciseLibrary\ExerciseLibraryExportService;
use App\ExerciseLibrary\GymExerciseRecordService;
use App\ExerciseLibrary\RecordFields;
use App\ExerciseLibrary\RecordFieldText;
use App\Http\Requests\UpdateGymExerciseRequest;
use App\Models\Exercise;
use App\Models\User;
use App\Services\ComponentBuilder as C;
use App\Services\Components\Interactive\FormComponentBuilder;
use App\Services\ExerciseTypes\LogTypeTable;
use Illuminate\Support\Str;

class ExerciseFormService
{
    /**
     * The record field the read-only "Logs as" line goes before: where the log type field once was.
     */
    private const LOGS_AS_BEFORE = 'equipment';

    /**
     * @var array<string, string>
     */
    private const STANDARD_FIELD_PLACEHOLDERS = [
        RecordFields::KIND_LIST => 'Comma-separated; a|b for either-or',
        RecordFields::KIND_ALIASES => 'Comma-separated; "quote one that has a comma"',
        RecordFields::KIND_BOOLEAN => 'true or false',
        RecordFields::KIND_INTEGER => 'A whole number',
        RecordFields::KIND_TIMESTAMP => 'YYYY-MM-DDTHH:MM:SS.sssZ',
    ];

    public function __construct(
        private ExerciseLibraryExportService $exportService,
        private GymExerciseRecordService $gymRecords,
        private EquipmentChoices $equipmentChoices,
    ) {}

    /**
     * Generate exercise form component for create/edit
     */
    public function generateExerciseForm(Exercise $exercise, User $user, string $action, string $method = 'POST'): array
    {
        if ($exercise->exists && $exercise->isGlobal()) {
            return $this->generateStandardExerciseForm($exercise, $user, $action, $method);
        }

        if ($exercise->exists && $exercise->isGymOwned()) {
            return $this->generateGymExerciseForm($exercise, $user, $action, $method);
        }

        $isEdit = $exercise->exists;
        $canCreateGlobal = $user->hasRole('Admin');
        
        $form = C::form('exercise-form', $isEdit ? 'Edit Exercise' : 'Create Exercise')
            ->formAction($action);
            
        // Add method override for PUT requests
        if ($method !== 'POST') {
            $form->hiddenField('_method', $method);
        }
        
        $form->textField(
            'name',
            'Exercise Name',
            (string) old('name', $exercise->name ?? ''),
            'Enter the exercise name'
        );
        
        // Description field
        $form->textareaField(
            'description',
            'Description',
            (string) old('description', $exercise->description ?? ''),
            'Optional description of the exercise'
        );
        
        if ($isEdit) {
            $this->logTypeLine($form, $exercise);
        }

        $form->selectField(
            'equipment_choice',
            'Equipment',
            $this->getEquipmentChoiceOptions(),
            old('equipment_choice', $exercise->exists ? $this->equipmentChoices->choiceFor($exercise->equipment) : '')
        );
        
        // Show in feed checkbox
        $form->checkboxField(
            'show_in_feed',
            'Show in PR Feed',
            old('show_in_feed', $exercise->show_in_feed ?? false),
            'When enabled, PRs for this exercise will appear in the social feed'
        );
        
        // Submit button
        $form->submitButton($isEdit ? 'Update Exercise' : 'Create Exercise');
        
        // Add validation error messages
        $this->addValidationErrors($form);
        
        return $form->build();
    }
    
    /**
     * The edit form for a standard exercise: every record field as plain text, Logger's own description
     * and feed flag, and a required reason. Read-only, with no submit button, for anyone who isn't an
     * exercise-library editor.
     */
    private function generateStandardExerciseForm(Exercise $exercise, User $user, string $action, string $method): array
    {
        $form = C::form('exercise-form', 'Edit Exercise')->formAction($action);
        $form->hiddenField('_method', $method);

        if (! ExerciseLibraryEditors::includes($user)) {
            $form->message('info', 'Only exercise library editors can change a standard exercise.');
            $form->hideSubmitButton();
        }

        $record = $this->exportService->record($exercise);

        foreach (RecordFields::SETTABLE as $field => $definition) {
            $input = $definition['column'] ?? 'aliases';
            $label = Str::headline($field);
            $value = old($input, RecordFieldText::format($definition['kind'], $record[$field]));

            if ($field === self::LOGS_AS_BEFORE) {
                $this->logTypeLine($form, $exercise);
            }

            match (true) {
                $definition['kind'] === RecordFields::KIND_MAP => $form->textareaField($input, $label, (string) $value, 'One region=value per line'),
                default => $form->textField($input, $label, (string) $value, self::STANDARD_FIELD_PLACEHOLDERS[$definition['kind']] ?? ''),
            };
        }

        $form->textareaField('description', 'Description', (string) old('description', $exercise->description ?? ''), 'Optional description of the exercise');
        $form->checkboxField('show_in_feed', 'Show in PR Feed', (bool) old('show_in_feed', $exercise->show_in_feed ?? false), 'When enabled, PRs for this exercise will appear in the social feed');
        $form->textField('reason', 'Reason', (string) old('reason', ''), 'Why this change? (required)');

        $form->submitButton('Update Exercise');

        if ($errors = session('errors')) {
            foreach ($errors->all() as $error) {
                $form->message('error', $error);
            }
        }

        return $form->build();
    }

    /**
     * The edit form for a gym's exercise. On a standard id, "Set by <gym>" holds each field the gym set,
     * with the standard value as its description and a "Use the standard value" box that clears it, and
     * "From the standard library" holds every other field filled in with the standard value. The `aliases`
     * field holds the gym's own spellings, with the standard aliases as its description. A gym-only
     * exercise has one section with every field. The category isn't on the form (#154): a save keeps it.
     * Read-only, with no submit button, for anyone who isn't an exercise-library editor. A last section
     * holds an optional reason, kept in the change history (#91).
     */
    private function generateGymExerciseForm(Exercise $exercise, User $user, string $action, string $method): array
    {
        $gymName = $exercise->gym->name;
        $form = C::form('exercise-form', 'Edit Exercise')->formAction($action);
        $form->hiddenField('_method', $method);

        if (! ExerciseLibraryEditors::includes($user)) {
            $form->message('info', 'Only exercise library editors can change a gym exercise.');
            $form->hideSubmitButton();
        }

        if ($exercise->retired_at !== null) {
            $form->message('info', "{$gymName} has removed this exercise. It stays for the athletes who logged on it, and comes back when the gym saves it again.");
            $form->hideSubmitButton();
        }

        if ($errors = session('errors')) {
            foreach ($errors->all() as $error) {
                $form->message('error', $error);
            }
        }

        $gymRecord = $this->gymRecords->storedRecord($exercise);
        $standardRecord = $this->gymRecords->standardRecordsFor([$exercise->canonical_name])[$exercise->canonical_name] ?? null;

        if ($standardRecord === null) {
            $form->section("{$gymName}'s exercise");
            foreach (UpdateGymExerciseRequest::formFields() as $field => $definition) {
                if ($field === self::LOGS_AS_BEFORE) {
                    $this->logTypeLine($form, $exercise);
                }

                $value = $field === 'aliases' ? ($gymRecord['aliases'] ?? []) : ($gymRecord[$field] ?? null);
                $this->recordField($form, $field, $definition, $value, null);
            }
        } else {
            $cleared = $gymRecord[RecordFields::CLEARS] ?? [];
            $isSetByGym = fn (string $field): bool => $field === 'aliases'
                ? ($gymRecord['aliases'] ?? []) !== []
                : array_key_exists($field, $gymRecord) || in_array($field, $cleared, true);

            $form->section("Set by {$gymName}");
            foreach (UpdateGymExerciseRequest::formFields() as $field => $definition) {
                if (! $isSetByGym($field)) {
                    continue;
                }

                $this->recordField($form, $field, $definition, $gymRecord[$field] ?? null, $this->standardDescription($definition['kind'], $standardRecord[$field] ?? null));
                if ($field !== 'aliases') {
                    $form->checkboxField('use_standard_'.$definition['column'], 'Use the standard value', false);
                }
            }

            $form->section('From the standard library');
            foreach (UpdateGymExerciseRequest::formFields() as $field => $definition) {
                if ($field === self::LOGS_AS_BEFORE) {
                    $this->logTypeLine($form, $exercise);
                }

                if ($isSetByGym($field)) {
                    continue;
                }

                $value = $field === 'aliases' ? [] : ($standardRecord[$field] ?? null);
                $description = $field === 'aliases' ? $this->standardDescription($definition['kind'], $standardRecord['aliases'] ?? []) : null;
                $this->recordField($form, $field, $definition, $value, $description);
            }
        }

        $form->section('Reason');
        $form->textField('reason', 'Reason', (string) old('reason', ''), 'Why this change? (optional)');

        $form->submitButton('Update Exercise');

        return $form->build();
    }

    /**
     * One record field as its plain-text input, under its column (`aliases` for the aliases). Next to a
     * standard record, the aliases field holds only the gym's own spellings.
     *
     * @param  array{column: string|null, kind: string}  $definition
     */
    private function recordField(FormComponentBuilder $form, string $field, array $definition, mixed $value, ?string $description): void
    {
        $input = $definition['column'] ?? 'aliases';
        $label = $field === 'aliases' && $description !== null ? "The gym's own spellings" : Str::headline($field);
        $text = (string) old($input, RecordFieldText::format($definition['kind'], $value));

        match (true) {
            $definition['kind'] === RecordFields::KIND_MAP => $form->textareaField($input, $label, $text, 'One region=value per line', null, $description),
            default => $form->textField($input, $label, $text, self::STANDARD_FIELD_PLACEHOLDERS[$definition['kind']] ?? '', $description),
        };
    }

    private function standardDescription(string $kind, mixed $standardValue): string
    {
        $text = RecordFieldText::format($kind, $standardValue);

        return 'Standard: '.($text === '' ? 'none' : $text);
    }

    /**
     * The exercise's resolved log type as a read-only "Logs as" line, where the log type select once was
     * (#128 S4, M7b): the rules derive it from the facts on save, and the record carries none (#132).
     */
    private function logTypeLine(FormComponentBuilder $form, Exercise $exercise): void
    {
        $logType = $exercise->log_type;
        $form->message('info', 'Logs as: '.($logType === null || $logType === '' ? 'not set' : LogTypeTable::labelFor($logType)));
    }

    /**
     * The equipment choices for an athlete's own exercise (#128 S3), which replace its log type select.
     *
     * @return list<array{value: string, label: string}>
     */
    private function getEquipmentChoiceOptions(): array
    {
        return [['value' => '', 'label' => 'Select Equipment'], ...$this->equipmentChoices->options()];
    }

    /**
     * Add validation error messages to the form
     */
    private function addValidationErrors($form): void
    {
        if ($errors = session('errors')) {
            if ($errors->has('name')) {
                $form->message('error', $errors->first('name'));
            }
            if ($errors->has('description')) {
                $form->message('error', $errors->first('description'));
            }
            if ($errors->has('equipment_choice')) {
                $form->message('error', $errors->first('equipment_choice'));
            }
            if ($errors->has('show_in_feed')) {
                $form->message('error', $errors->first('show_in_feed'));
            }
        }
    }
}