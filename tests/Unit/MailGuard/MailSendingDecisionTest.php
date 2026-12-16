<?php

namespace Tests\Unit\MailGuard;

use App\MailGuard\BasePathResolver;
use App\MailGuard\MailSendingDecision;
use PHPUnit\Framework\TestCase;

/**
 * #189 S1, G1: mail may leave only from a listed production folder under the `production` environment. The
 * environment can narrow the gate, never open it.
 */
class MailSendingDecisionTest extends TestCase
{
    private const PRODUCTION_PATHS = ['/home/forge/squirby.ai'];

    public function test_the_production_folder_under_production_may_send(): void
    {
        $this->assertTrue(MailSendingDecision::mayLeave('/home/forge/squirby.ai', 'production', self::PRODUCTION_PATHS));
    }

    public function test_the_production_folder_under_local_may_not_send(): void
    {
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/squirby.ai', 'local', self::PRODUCTION_PATHS));
    }

    public function test_the_production_folder_under_staging_or_testing_may_not_send(): void
    {
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/squirby.ai', 'staging', self::PRODUCTION_PATHS));
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/squirby.ai', 'testing', self::PRODUCTION_PATHS));
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/squirby.ai', 'Production', self::PRODUCTION_PATHS));
    }

    public function test_another_folder_under_production_may_not_send(): void
    {
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/dev.squirby.ai', 'production', self::PRODUCTION_PATHS));
        $this->assertFalse(MailSendingDecision::mayLeave('/Users/owner/Herd/logger', 'production', self::PRODUCTION_PATHS));
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/squirby.ai/current', 'production', self::PRODUCTION_PATHS));
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge', 'production', self::PRODUCTION_PATHS));
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/squirby.aix', 'production', self::PRODUCTION_PATHS));
    }

    public function test_an_empty_folder_or_list_may_not_send(): void
    {
        $this->assertFalse(MailSendingDecision::mayLeave('', 'production', self::PRODUCTION_PATHS));
        $this->assertFalse(MailSendingDecision::mayLeave('/', 'production', ['/']));
        $this->assertFalse(MailSendingDecision::mayLeave('/home/forge/squirby.ai', 'production', []));
        $this->assertFalse(MailSendingDecision::mayLeave('', 'production', ['']));
    }

    public function test_a_trailing_slash_on_either_side_resolves_the_same(): void
    {
        $this->assertTrue(MailSendingDecision::mayLeave('/home/forge/squirby.ai/', 'production', self::PRODUCTION_PATHS));
        $this->assertTrue(MailSendingDecision::mayLeave('/home/forge/squirby.ai', 'production', ['/home/forge/squirby.ai/']));
    }

    public function test_a_symlinked_folder_resolves_to_its_real_path(): void
    {
        $realFolder = sys_get_temp_dir().'/mail-guard-real-'.bin2hex(random_bytes(4));
        $link = sys_get_temp_dir().'/mail-guard-link-'.bin2hex(random_bytes(4));
        mkdir($realFolder);
        symlink($realFolder, $link);

        try {
            $resolved = BasePathResolver::realPathOf($link.'/');

            $this->assertSame(realpath($realFolder), $resolved);
            $this->assertTrue(MailSendingDecision::mayLeave($resolved, 'production', [realpath($realFolder)]));
            $this->assertFalse(MailSendingDecision::mayLeave($resolved, 'production', [$link]));
        } finally {
            unlink($link);
            rmdir($realFolder);
        }
    }

    public function test_a_folder_that_does_not_exist_resolves_to_itself_without_its_trailing_slash(): void
    {
        $this->assertSame('/no/such/folder', BasePathResolver::realPathOf('/no/such/folder/'));
    }

    public function test_the_decision_and_its_config_never_read_the_environment_file(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (['config/mail_guard.php', 'app/MailGuard/MailSendingDecision.php', 'app/MailGuard/BasePathResolver.php', 'app/MailGuard/MailGate.php'] as $file) {
            $this->assertFileExists($root.'/'.$file);
            $source = file_get_contents($root.'/'.$file);

            $this->assertDoesNotMatchRegularExpression('/\benv\s*\(|getenv|\$_ENV|\$_SERVER|APP_URL|->getHost|request\(/', $source, $file);
        }
    }

    public function test_the_committed_list_names_the_production_site_folder(): void
    {
        $this->assertFileExists(dirname(__DIR__, 3).'/config/mail_guard.php');
        $config = require dirname(__DIR__, 3).'/config/mail_guard.php';

        $this->assertSame(['/home/forge/squirby.ai'], $config['production_base_paths']);
    }
}
