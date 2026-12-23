<?php

namespace Tests\Feature;

use App\Models\SystemAlert;
use Tests\Support\PanelTestCase;

/** The login limits and the alerts count by IP: a visitor must not be able to choose theirs. */
class VisitorAddressTest extends PanelTestCase
{
    private function guess(int $i): string
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/login', [
            'email'         => 'victim@example.com',
            'password'      => 'wrong-' . $i,
            'form_start_ts' => time() - 10,
        ], ['X-Forwarded-For' => "198.51.100.{$i}", 'Forwarded' => "for=198.51.100.{$i}"]);

        return implode(' ', session('errors')?->all() ?? []);
    }

    public function test_a_made_up_address_does_not_reset_the_login_limit(): void
    {
        $this->user(true);

        for ($i = 1; $i <= 5; $i++) {
            $this->assertStringContainsString('do not match', $this->guess($i));
        }

        $this->assertStringContainsString('Too many', $this->guess(6));
        $this->assertStringContainsString(
            '203.0.113.9',
            SystemAlert::query()->where('type', SystemAlert::TYPE_LOGIN_LOCKOUT)->sole()->title
        );
    }

    public function test_a_made_up_host_does_not_reach_the_links(): void
    {
        $this->user(true);

        $location = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('/sites', ['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Port' => '8443'])
            ->headers->get('Location');

        $this->assertStringNotContainsString('evil.example', $location);
        $this->assertStringNotContainsString('8443', $location);
    }

    public function test_https_still_works_behind_a_proxy(): void
    {
        $this->user(true);

        $location = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('/sites', ['X-Forwarded-Proto' => 'https'])->headers->get('Location');

        $this->assertStringStartsWith('https://', $location);
    }

    public function test_a_proxy_named_in_the_settings_is_believed(): void
    {
        config(['pete.trusted_proxies' => '203.0.113.0/24, 10.0.0.1']);
        $this->user(true);

        for ($i = 1; $i <= 7; $i++) {
            $this->assertStringContainsString('do not match', $this->guess($i));
        }
    }
}
