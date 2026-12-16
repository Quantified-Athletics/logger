<?php

namespace Tests\Feature\DevMail;

use App\Mail\AthleteFeedbackEmail;
use App\MailGuard\BasePathResolver;
use App\MailGuard\Models\CapturedMail;
use App\Models\Role;
use App\Models\User;
use App\Sync\FeedbackEmail\FeedbackEmailFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * #189 S3, G4 and G5: `/dev/mail` lists the emails the gate kept ("Captured", first, newest first) and shows each
 * as a queued email is shown. The page exists wherever the gate blocks mail: open under `local`, admin-only
 * elsewhere (anyone else gets 404), and never on the production site. Viewing changes nothing.
 */
class CapturedMailOutboxTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTION_FOLDER = '/home/forge/squirby.ai';

    private const DEV_FOLDER = '/home/forge/dev.squirby.ai';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.default' => 'array',
            'mail.from.address' => 'hello@squirby.test',
            'mail.from.name' => 'Squirby',
            'mail_guard.production_base_paths' => [self::PRODUCTION_FOLDER],
        ]);
    }

    public function test_the_captured_list_comes_first_newest_first_with_subject_to_when_and_mailer(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'local');
        Carbon::setTestNow('2026-12-16 09:00:00');
        $this->capture(['subject' => 'Older held email', 'to_addresses' => [['address' => 'first@example.com', 'name' => null]], 'mailer' => 'smtp']);
        Carbon::setTestNow('2026-12-16 11:30:00');
        $this->capture(['subject' => 'Newer held email', 'to_addresses' => [['address' => 'second@example.com', 'name' => 'Second Person']], 'mailer' => 'mailgun']);

        $response = $this->get('/dev/mail')->assertOk();

        $response->assertSeeInOrder([
            'Captured',
            'Newer held email', 'Second Person &lt;second@example.com&gt;', '2026-12-16 11:30:00', 'mailgun',
            'Older held email', 'first@example.com', '2026-12-16 09:00:00', 'smtp',
            'Queued mail',
            'Preview by feedback',
        ], false);
    }

    public function test_the_captured_list_says_when_nothing_was_kept(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'local');

        $this->get('/dev/mail')->assertOk()->assertSee('Captured')->assertSee('No email was held back.');
    }

    public function test_a_held_back_feedback_email_shows_its_headers_sandboxed_html_text_and_raw_data(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'local');
        Mail::to('owner@example.com')->send(AthleteFeedbackEmail::fromFacts($this->feedbackFacts()));
        $captured = CapturedMail::query()->sole();

        $this->get('/dev/mail')->assertOk()->assertSee("/dev/mail/captured/{$captured->id}");
        $response = $this->get("/dev/mail/captured/{$captured->id}")->assertOk();

        $response->assertSeeInOrder([
            'From', 'Alex Doe via Squirby &lt;hello@squirby.test&gt;',
            'Reply-To', 'alex@example.com',
            'To', 'owner@example.com',
            'Subject', 'Alex Doe · Peak Wed Dec 16: &quot;Knee felt off on the squats&quot;',
        ], false);
        $response->assertSee('<iframe sandbox="" srcdoc="'.e((string) $captured->html_body).'"', false);
        $response->assertSee('<pre>'.e((string) $captured->text_body).'</pre>', false);
        $response->assertSee('Raw data');
        $response->assertSee('&quot;device_id&quot;: &quot;3f2a9c1b-7d4e-4c1a-9f00-0123456789ab&quot;', false);
        $response->assertSeeInOrder(['Mailer', 'array', 'Held back by', self::DEV_FOLDER, 'local'], false);
    }

    public function test_a_captured_email_without_raw_data_shows_no_raw_data_tab(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'local');
        $captured = $this->capture(['subject' => 'Plain held email', 'text_body' => 'Just text', 'html_body' => '<p>Just html</p>']);

        $response = $this->get("/dev/mail/captured/{$captured->id}")->assertOk();

        $response->assertSee('Plain held email');
        $response->assertSee('Just text');
        $response->assertDontSee('id="tab-raw"', false);
    }

    public function test_an_unknown_captured_email_is_not_found(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'local');

        $this->get('/dev/mail/captured/999')->assertNotFound();
    }

    public function test_under_local_a_non_production_folder_is_open_to_a_guest(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'local');
        $captured = $this->capture();

        $this->get('/dev/mail')->assertOk();
        $this->get("/dev/mail/captured/{$captured->id}")->assertOk();
    }

    public function test_under_staging_a_guest_gets_not_found(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'staging');
        $captured = $this->capture();

        $this->get('/dev/mail')->assertNotFound();
        $this->get("/dev/mail/captured/{$captured->id}")->assertNotFound();
        $this->get('/dev/mail/feedback/1')->assertNotFound();
        $this->get('/dev/mail/jobs/1')->assertNotFound();
    }

    public function test_under_staging_a_signed_in_non_admin_gets_not_found(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'staging');
        $captured = $this->capture();
        $this->actingAs(User::factory()->create());

        $this->get('/dev/mail')->assertNotFound();
        $this->get("/dev/mail/captured/{$captured->id}")->assertNotFound();
    }

    public function test_under_staging_an_admin_sees_the_outbox(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'staging');
        $captured = $this->capture(['subject' => 'Held on the dev server']);
        $this->actingAs($this->admin());

        $this->get('/dev/mail')->assertOk()->assertSee('Held on the dev server');
        $this->get("/dev/mail/captured/{$captured->id}")->assertOk()->assertSee('Held on the dev server');
    }

    public function test_a_non_production_folder_under_production_is_admin_only(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'production');

        $this->get('/dev/mail')->assertNotFound();
        $this->actingAs($this->admin());
        $this->get('/dev/mail')->assertOk();
    }

    public function test_the_production_site_never_registers_the_outbox(): void
    {
        $this->forgetOutboxRoutes();
        $this->loadOutboxRoutesFrom(self::PRODUCTION_FOLDER, 'production');

        $this->assertFalse(Route::has('dev-mail.index'));
        $this->assertFalse(Route::has('dev-mail.captured'));
    }

    public function test_the_production_site_answers_not_found_to_everyone_even_an_admin(): void
    {
        $captured = $this->capture();
        $this->loadOutboxRoutesFrom(self::PRODUCTION_FOLDER, 'production');

        $this->get('/dev/mail')->assertNotFound();
        $this->get("/dev/mail/captured/{$captured->id}")->assertNotFound();
        $this->actingAs($this->admin());
        $this->get('/dev/mail')->assertNotFound();
        $this->get("/dev/mail/captured/{$captured->id}")->assertNotFound();
        $this->get('/dev/mail/feedback/1')->assertNotFound();
    }

    public function test_viewing_captured_mail_sends_nothing_and_changes_no_row(): void
    {
        $this->loadOutboxRoutesFrom(self::DEV_FOLDER, 'local');
        Mail::to('owner@example.com')->send(AthleteFeedbackEmail::fromFacts($this->feedbackFacts()));
        $captured = CapturedMail::query()->sole();
        $this->insertJobRow();
        $jobsBefore = DB::table('jobs')->orderBy('id')->get()->map(fn ($job): array => (array) $job)->all();
        $capturedBefore = DB::table('captured_mails')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        Mail::fake();
        Queue::fake();

        $this->get('/dev/mail')->assertOk();
        $this->get("/dev/mail/captured/{$captured->id}")->assertOk();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        $this->assertSame($jobsBefore, DB::table('jobs')->orderBy('id')->get()->map(fn ($job): array => (array) $job)->all());
        $this->assertSame($capturedBefore, DB::table('captured_mails')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all());
    }

    /**
     * Stands this app in the given folder and environment, then loads the outbox's routes file as the app would.
     */
    private function loadOutboxRoutesFrom(string $basePath, string $environment): void
    {
        $this->app->instance(BasePathResolver::class, new class($basePath) extends BasePathResolver
        {
            public function __construct(private string $fixedPath) {}

            public function resolve(): string
            {
                return $this->fixedPath;
            }
        });
        $this->app['env'] = $environment;
        Route::middleware('web')->group(base_path('routes/dev-mail.php'));
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    /**
     * Drops the outbox routes the test app registered at boot, so the routes file is judged on its own.
     */
    private function forgetOutboxRoutes(): void
    {
        $kept = new \Illuminate\Routing\RouteCollection;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'dev/mail')) {
                $kept->add($route);
            }
        }
        Route::setRoutes($kept);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function capture(array $overrides = []): CapturedMail
    {
        return CapturedMail::query()->create(array_merge([
            'from_address' => 'hello@squirby.test',
            'from_name' => 'Squirby',
            'reply_to_addresses' => [],
            'to_addresses' => [['address' => 'owner@example.com', 'name' => null]],
            'cc_addresses' => [],
            'bcc_addresses' => [],
            'subject' => 'A held email',
            'html_body' => '<p>Hello</p>',
            'text_body' => 'Hello',
            'attachment_names' => [],
            'mailer' => 'mailgun',
            'base_path' => self::DEV_FOLDER,
            'environment' => 'local',
        ], $overrides));
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Admin']));

        return $admin;
    }

    private function insertJobRow(): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SomethingElse', 'data' => []]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->addMinutes(2)->getTimestamp(),
            'created_at' => now()->getTimestamp(),
        ]);
    }

    private function feedbackFacts(): FeedbackEmailFacts
    {
        return new FeedbackEmailFacts(
            feedback: [
                'date' => '2026-12-16',
                'track' => 'peak',
                'device_id' => '3f2a9c1b-7d4e-4c1a-9f00-0123456789ab',
                'user_id' => 7,
                'program_uuid' => '11111111-2222-3333-4444-555555555555',
                'workout_id' => 'w2d3',
                'workout_uuid' => '66666666-7777-8888-9999-000000000000',
                'reported_name' => 'Sam',
                'comment' => 'Knee felt off on the squats',
                'reactions' => null,
                'context' => null,
            ],
            userName: 'Alex Doe',
            userEmail: 'alex@example.com',
            programName: 'Winter Block',
            historyCount: 3,
            lastOtherDate: '2026-12-14',
            alreadyEmailed: false,
        );
    }
}
