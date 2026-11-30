<?php

namespace App\Services;

use App\ExerciseLibrary\ExerciseLibraryEditors;
use App\ExerciseLibrary\ExerciseLibraryHistoryService;
use App\ExerciseLibrary\RecordFields;
use App\ExerciseLibrary\RecordFieldText;
use App\Models\Exercise;
use App\Models\User;
use App\Services\ComponentBuilder as C;
use App\Services\ExerciseTypes\LogTypeTable;
use Illuminate\Support\Str;

class ExerciseFormService
{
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

    public function __construct(private ExerciseLibraryHistoryService $history) {}

    /**
     * Generate exercise form component for create/edit
     */
    public function generateExerciseForm(Exercise $exercise, User $user, string $action, string $method = 'POST'): array
    {
        if ($exercise->exists && $exercise->isGlobal()) {
            return $this->generateStandardExerciseForm($exercise, $user, $action, $method);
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
        
        // Log type field
        $form->selectField(
            'log_type',
            'Log Type',
            $this->getLogTypeOptions(),
            old('log_type', $exercise->exists ? ($exercise->log_type ?? '') : '')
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

        $record = $this->history->record($exercise);

        foreach (RecordFields::SETTABLE as $field => $definition) {
            $input = $definition['column'] ?? 'aliases';
            $label = Str::headline($field);
            $value = old($input, RecordFieldText::format($definition['kind'], $record[$field]));

            match (true) {
                $field === 'logType' => $form->selectField($input, $label, $this->getLogTypeOptions(), $value),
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
     * The log type options for the select field, in the table's order.
     *
     * @return list<array{value: string, label: string}>
     */
    private function getLogTypeOptions(): array
    {
        $options = [['value' => '', 'label' => 'Select Log Type']];

        foreach (LogTypeTable::logTypes() as $logType) {
            $options[] = ['value' => $logType, 'label' => LogTypeTable::labelFor($logType)];
        }

        return $options;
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
            if ($errors->has('log_type')) {
                $form->message('error', $errors->first('log_type'));
            }
            if ($errors->has('show_in_feed')) {
                $form->message('error', $errors->first('show_in_feed'));
            }
        }
    }
}