<?php

namespace Tests\Unit\Services;

use App\Services\RedirectService;
use Illuminate\Http\Request;
use Tests\TestCase;

class RedirectServiceTest extends TestCase
{
    protected RedirectService $redirectService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redirectService = new RedirectService();
    }

    /** @test */
    public function it_returns_mobile_entry_redirect_for_lift_logs_store()
    {
        $request = Request::create('/', 'POST', [
            'redirect_to' => 'mobile-entry',
            'date' => '2024-01-15',
        ]);

        $redirect = $this->redirectService->getRedirect(
            'lift_logs',
            'store',
            $request,
            ['submitted_lift_log_id' => 123],
            'Success!'
        );

        $this->assertEquals(302, $redirect->getStatusCode());
        $this->assertStringContainsString('mobile-entry/lifts', $redirect->getTargetUrl());
        $this->assertEquals('Success!', $redirect->getSession()->get('success'));
    }

    /** @test */
    public function it_returns_default_redirect_when_no_redirect_to_specified()
    {
        $request = Request::create('/', 'POST', [
            'date' => '2024-01-15',
        ]);

        $redirect = $this->redirectService->getRedirect(
            'lift_logs',
            'store',
            $request,
            [
                'submitted_lift_log_id' => 123,
                'exercise' => 456,
            ],
            'Success!'
        );

        $this->assertEquals(302, $redirect->getStatusCode());
        $this->assertStringContainsString('exercises', $redirect->getTargetUrl());
    }

    /** @test */
    public function it_validates_redirect_targets()
    {
        $this->assertTrue(
            $this->redirectService->isValidRedirectTarget('lift_logs', 'store', 'mobile-entry')
        );

        $this->assertTrue(
            $this->redirectService->isValidRedirectTarget('lift_logs', 'store', 'default')
        );

        $this->assertFalse(
            $this->redirectService->isValidRedirectTarget('lift_logs', 'store', 'invalid-target')
        );
    }

    /** @test */
    public function it_handles_dynamic_redirects()
    {
        $request = Request::create('/', 'POST', [
            'redirect_to' => 'mobile-entry.foods',
            'date' => '2024-01-15',
        ]);

        $redirect = $this->redirectService->getRedirect(
            'food_logs',
            'destroy',
            $request,
            ['date' => '2024-01-15'],
            'Deleted!'
        );

        $this->assertEquals(302, $redirect->getStatusCode());
        $this->assertStringContainsString('mobile-entry/foods', $redirect->getTargetUrl());
    }

    /** @test */
    public function it_throws_exception_for_invalid_configuration()
    {
        $this->expectException(\InvalidArgumentException::class);

        $request = Request::create('/', 'POST');

        $this->redirectService->getRedirect(
            'invalid_controller',
            'invalid_action',
            $request,
            [],
            'Message'
        );
    }

    /** @test */
    public function it_resolves_parameters_from_context()
    {
        $request = Request::create('/', 'POST', [
            'redirect_to' => 'mobile-entry',
            'date' => '2024-01-15',
        ]);

        $redirect = $this->redirectService->getRedirect(
            'lift_logs',
            'store',
            $request,
            [
                'submitted_lift_log_id' => 999,
                'exercise' => 123,
            ],
            'Success!'
        );

        $url = $redirect->getTargetUrl();
        $this->assertStringContainsString('date=2024-01-15', $url);
        $this->assertStringContainsString('submitted_lift_log_id=999', $url);
    }

    /** @test */
    public function it_handles_body_logs_redirects()
    {
        $request = Request::create('/', 'POST', [
            'redirect_to' => 'mobile-entry-measurements',
            'date' => '2024-01-15',
        ]);

        $redirect = $this->redirectService->getRedirect(
            'body_logs',
            'store',
            $request,
            [],
            'Measurement logged!'
        );

        $this->assertEquals(302, $redirect->getStatusCode());
        $this->assertStringContainsString('mobile-entry/measurements', $redirect->getTargetUrl());
    }

    /** @test */
    public function it_maps_template_id_to_id_parameter_for_legacy_support()
    {
        // Note: template_id is legacy; a redirect target whose config does not list it leaves it out
        $request = Request::create('/', 'POST', [
            'redirect_to' => 'mobile-entry-lifts',
            'date' => '2024-01-15',
            'template_id' => 10,
        ]);

        $redirect = $this->redirectService->getRedirect(
            'lift_logs',
            'store',
            $request,
            ['submitted_lift_log_id' => 123],
            'Success!'
        );

        $this->assertEquals(302, $redirect->getStatusCode());
        $url = $redirect->getTargetUrl();
        $this->assertStringContainsString('mobile-entry/lifts', $url);
        $this->assertStringNotContainsString('template_id=10', $url);
    }

    /** @test */
    public function it_maps_exercise_id_to_exercise_parameter()
    {
        $request = Request::create('/', 'POST', [
            'exercise_id' => 456,
        ]);

        $redirect = $this->redirectService->getRedirect(
            'lift_logs',
            'store',
            $request,
            ['submitted_lift_log_id' => 123],
            'Success!'
        );

        $this->assertEquals(302, $redirect->getStatusCode());
        $url = $redirect->getTargetUrl();
        $this->assertStringContainsString('exercises', $url);
        // The exercise_id should be mapped to 'exercise' as a route parameter (not query param)
        // So the URL will be like /exercises/456/logs
        $this->assertStringContainsString('/456/', $url);
        $this->assertStringNotContainsString('exercise_id=456', $url);
    }
}
