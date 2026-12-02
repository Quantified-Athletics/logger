<?php

namespace Tests\Feature\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The browser apps that call Logger's sync API from their own origin: Athlete, Prism and Relay's web UI (its
 * email/password sign-in posts to /api/sync/login). These read config/cors.php's default, as on a box without
 * CORS_ALLOWED_ORIGINS.
 */
class CorsAllowedOriginsTest extends TestCase
{
    public static function clientOrigins(): array
    {
        return [
            'athlete' => ['https://flagship.squirby.ai'],
            'prism' => ['https://prism.squirby.ai'],
            'relay' => ['https://relay.squirby.ai'],
        ];
    }

    #[DataProvider('clientOrigins')]
    public function test_the_sign_in_preflight_allows_each_client_app(string $origin): void
    {
        $this->useDefaultAllowedOrigins();

        $response = $this->call('OPTIONS', '/api/sync/login', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
        ]);

        $this->assertSame($origin, $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_an_unlisted_origin_is_not_allowed(): void
    {
        $this->useDefaultAllowedOrigins();

        $response = $this->call('OPTIONS', '/api/sync/login', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    private function useDefaultAllowedOrigins(): void
    {
        $key = 'CORS_ALLOWED_ORIGINS';
        $saved = getenv($key);
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        try {
            $cors = require config_path('cors.php');
        } finally {
            if ($saved !== false) {
                putenv("$key=$saved");
            }
        }
        config(['cors.allowed_origins' => $cors['allowed_origins'], 'cors.allowed_origins_patterns' => []]);
    }
}
