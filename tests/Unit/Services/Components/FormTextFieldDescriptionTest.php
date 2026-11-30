<?php

namespace Tests\Unit\Services\Components;

use App\Services\Components\Interactive\FormComponentBuilder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * M1 S3 (#74): a text field takes an optional description, as a checkbox does, and the field template
 * renders it.
 */
class FormTextFieldDescriptionTest extends TestCase
{
    #[Test]
    public function a_text_field_carries_its_description(): void
    {
        $form = (new FormComponentBuilder('f'))
            ->textField('video', 'Video', 'a.mp4', '', 'Standard: b.mp4')
            ->textField('name', 'Name')
            ->build();

        $this->assertSame('Standard: b.mp4', $form['data']['numericFields'][0]['description']);
        $this->assertNull($form['data']['numericFields'][1]['description']);
    }

    #[Test]
    public function the_field_template_renders_a_text_fields_description(): void
    {
        $form = (new FormComponentBuilder('f'))->textField('video', 'Video', 'a.mp4', '', 'Standard: b.mp4')->build();

        $html = view('mobile-entry.components.form-field', ['field' => $form['data']['numericFields'][0], 'data' => $form['data']])->render();

        $this->assertStringContainsString('Standard: b.mp4', $html);
        $this->assertStringContainsString('value="a.mp4"', $html);
    }
}
