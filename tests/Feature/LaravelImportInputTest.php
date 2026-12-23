<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PanelTestCase;

/**
 * Hostile values are refused before anything runs. No fake here on purpose: a value that got
 * through would really run, and leave the marker file behind.
 */
class LaravelImportInputTest extends PanelTestCase
{
    private function import(string $url, string $branch): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user(true))->postJson('/laravel-manager', [
            'action_name'        => 'import_laravel',
            'laravel_url_visual' => 'app.example.com',
            'laravel_git'        => $url,
            'laravel_git_branch' => $branch,
        ]);
    }

    private function marker(): string
    {
        return sys_get_temp_dir() . '/pete-injected';
    }

    protected function setUp(): void
    {
        parent::setUp();
        @unlink($this->marker());
    }

    public static function hostileUrls(): array
    {
        $run = 'touch /tmp/pete-injected';

        return [
            'semicolon'        => ["https://127.0.0.1:1/a.git; {$run};"],
            'substitution'     => ["https://127.0.0.1:1/$({$run})"],
            'backticks'        => ["https://127.0.0.1:1/`{$run}`"],
            'newline'          => ["https://127.0.0.1:1/a.git\n{$run}\n#"],
            'option'           => ['--upload-pack=touch${IFS}/tmp/pete-injected'],
            'ext transport'    => ['ext::sh -c "touch /tmp/pete-injected"'],
            'ssh option host'  => ['ssh://-oProxyCommand=touch${IFS}/tmp/pete-injected/x'],
            'scp option host'  => ['git@-oProxyCommand=x:owner/repo.git'],
            'scp option path'  => ['git@127.0.0.1:-x/repo.git'],
            'local folder'     => ['/var/www/html/Pete'],
            'file scheme'      => ['file:///var/www/html/Pete'],
            'plain http'       => ['http://127.0.0.1:1/a.git'],
            'space'            => ['https://127.0.0.1:1/a b.git'],
        ];
    }

    #[DataProvider('hostileUrls')]
    public function test_a_hostile_url_is_refused(string $url): void
    {
        $response = $this->import($url, 'main');

        $this->assertFileDoesNotExist($this->marker(), 'The repository URL ran as a command.');
        $response->assertStatus(422)->assertJsonValidationErrors('laravel_git', 'errors');
        $this->assertDatabaseMissing('sites', ['url' => 'app.example.com']);
        $this->assertDirectoryDoesNotExist($this->root . '/www/appexamplecom');
    }

    public static function hostileBranches(): array
    {
        $run = 'touch /tmp/pete-injected';

        return [
            'semicolon'    => ["main; {$run};"],
            'substitution' => ["$({$run})"],
            'backticks'    => ["`{$run}`"],
            'newline'      => ["main\n{$run}\nx"],
            'option'       => ['--upload-pack=x'],
            'parent'       => ['../../main'],
            'dots'         => ['main..other'],
            'space'        => ['main other'],
        ];
    }

    #[DataProvider('hostileBranches')]
    public function test_a_hostile_branch_is_refused(string $branch): void
    {
        $response = $this->import('https://127.0.0.1:1/a.git', $branch);

        $this->assertFileDoesNotExist($this->marker(), 'The branch ran as a command.');
        $response->assertStatus(422)->assertJsonValidationErrors('laravel_git_branch', 'errors');
        $this->assertDatabaseMissing('sites', ['url' => 'app.example.com']);
    }

    public static function switches(): array
    {
        return [
            'firewall'      => ['/admin/security/toggle', 'security_status_sw', 'security_status'],
            'server status' => ['/admin/server/status/toggle', 'server_status_sw', 'server_status'],
            'phpMyAdmin'    => ['/admin/phpmyadmin/toggle', 'phpmyadmin_status_sw', 'phpmyadmin_status'],
        ];
    }

    #[DataProvider('switches')]
    public function test_an_admin_switch_takes_only_on_or_off(string $uri, string $field, string $option): void
    {
        $this->actingAs($this->user(true));
        \App\Models\Option::create_or_update_meta($option, 'off');

        foreach (['off; touch /tmp/pete-injected;', '$(touch /tmp/pete-injected)', 'ON', '1', '', null, ['on']] as $value) {
            $response = $this->postJson($uri, [$field => $value]);

            $this->assertFileDoesNotExist($this->marker(), 'The switch value ran as a command.');
            $response->assertStatus(422);
        }
        $this->postJson($uri, [])->assertStatus(422);

        $this->assertSame('off', \App\Models\Option::get_meta_value($option));
    }
}
