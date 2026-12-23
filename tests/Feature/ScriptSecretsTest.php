<?php

namespace Tests\Feature;

use App\Models\LaravelSite;
use App\Models\Site;
use App\Services\OMysql;
use App\Services\ScriptResult;
use App\Services\ScriptRunner;
use Illuminate\Support\Facades\Crypt;
use Tests\Support\FakeScriptRunner;
use Tests\Support\PanelTestCase;

/** What each feature hands to its script: secrets never as arguments, failures never as success. */
class ScriptSecretsTest extends PanelTestCase
{
    private FakeScriptRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = new FakeScriptRunner();
        $this->app->instance(ScriptRunner::class, $this->runner);
        $_ENV['APACHE_RELOAD_SECRET'] = $_SERVER['APACHE_RELOAD_SECRET'] = 'reload-secret-1';
    }

    private function importLaravel(string $url): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user(true))->postJson('/laravel-manager', [
            'action_name'        => 'import_laravel',
            'laravel_url_visual' => 'app.example.com',
            'laravel_git'        => $url,
            'laravel_git_branch' => 'main',
        ]);
    }

    private function dropDatabaseOf(Site|LaravelSite $site): void
    {
        OMysql::delete_database('db', $site->db_name);
        OMysql::drop_user($site->db_user);
    }

    public function test_a_public_repository_is_imported(): void
    {
        $this->importLaravel('https://github.com/laravel/laravel.git')->assertCreated();

        $run = $this->runner->only('laravel-manager/create_laravel.sh');
        $this->assertSame('https://github.com/laravel/laravel.git', $run['options']['-g']);
        $this->assertSame('main', $run['options']['-b']);
        $this->assertSame(['PETE_SITE_DB_PASSWORD'], array_keys($run['secrets']));
        $this->assertNotContains($run['secrets']['PETE_SITE_DB_PASSWORD'], $run['options']);
        $this->assertArrayNotHasKey('-p', $run['options'], 'The MySQL root password is not needed.');
        $this->dropDatabaseOf(LaravelSite::where('url', 'app.example.com')->firstOrFail());
    }

    public function test_a_token_in_the_repository_url_is_kept_out_of_arguments_and_the_database(): void
    {
        $this->importLaravel('https://oauth2:tok3n-tok3n@gitlab.com/team/app.git')->assertCreated();

        $run = $this->runner->only('laravel-manager/create_laravel.sh');
        $this->assertStringNotContainsString('tok3n', implode(' ', $run['options']));
        $this->assertSame('https://gitlab.com/team/app.git', $run['options']['-g']);
        $this->assertSame('tok3n-tok3n', $run['secrets']['PETE_GIT_PASSWORD']);

        $site = LaravelSite::where('url', 'app.example.com')->firstOrFail();
        $this->assertStringNotContainsString('tok3n', json_encode($site->getAttributes()));
        $this->dropDatabaseOf($site);
    }

    public function test_a_repository_that_cannot_be_fetched_leaves_nothing_behind(): void
    {
        $created = null;
        $this->runner->results['laravel-manager/create_laravel.sh'] = function (array $options) use (&$created) {
            $created = $options['-q'];

            return new ScriptResult(11, '', 'fatal: Remote branch main not found');
        };

        $this->importLaravel('https://github.com/laravel/none.git')
            ->assertStatus(422)
            ->assertJsonValidationErrors('laravel_git', 'errors')
            ->assertSee('Remote branch main not found');

        $this->assertDatabaseMissing('sites', ['url' => 'app.example.com']);
        $this->assertFalse(OMysql::databaseExists($created));
        $this->assertSame(['laravel-manager/create_laravel.sh'], $this->runner->scripts());
    }

    public function test_a_composer_failure_is_reported_and_the_site_kept(): void
    {
        $this->runner->results['laravel-manager/create_laravel.sh'] = new ScriptResult(LaravelSite::COMPOSER_FAILED, 'x', '', 'Your requirements could not be resolved');

        $this->importLaravel('https://github.com/laravel/laravel.git')->assertStatus(500);

        $site = LaravelSite::where('url', 'app.example.com')->firstOrFail();
        $this->assertStringContainsString('could not be resolved', $site->output);
        $this->dropDatabaseOf($site);
    }

    public function test_a_new_laravel_site_ignores_the_hidden_git_fields(): void
    {
        $this->actingAs($this->user(true))->postJson('/laravel-manager', [
            'action_name'        => 'new_laravel',
            'selected_version'   => '11.*',
            'laravel_url_visual' => 'app.example.com',
            'laravel_git'        => '',
            'laravel_git_branch' => null,
        ])->assertCreated();

        $run = $this->runner->only('laravel-manager/create_laravel.sh');
        $this->assertSame('New', $run['options']['-c']);
        $this->assertArrayNotHasKey('-g', $run['options']);
        $this->dropDatabaseOf(LaravelSite::where('url', 'app.example.com')->firstOrFail());
    }

    public function test_a_new_wordpress_site_keeps_its_database_password_out_of_arguments_and_output(): void
    {
        $this->actingAs($this->user());
        $site           = new Site();
        $site->user_id  = auth()->id();
        $site->url      = 'new.example.com';
        $site->app_name = 'WordPress';
        $site->set_project_name($site->url);
        $site->create_wordpress();

        $run      = $this->runner->only('create.sh');
        $password = Crypt::decryptString($site->db_password);
        $this->assertSame(['PETE_SITE_DB_PASSWORD' => $password], $run['secrets']);
        $this->assertNotContains($password, $run['options']);
        $this->assertStringNotContainsString($password, (string) $site->output);
        $this->dropDatabaseOf($site);
    }

    public function test_a_wordpress_site_whose_files_fail_is_not_created(): void
    {
        $created = null;
        $this->runner->results['create.sh'] = function (array $options) use (&$created) {
            $created = $options['-x'];

            return new ScriptResult(1, '', 'No space left on device');
        };
        $site          = new Site();
        $site->user_id = $this->user()->id;
        $site->url     = 'new.example.com';
        $site->set_project_name($site->url);

        try {
            $site->create_wordpress();
            $this->fail('The failure was reported as success.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No space left', $e->getMessage());
        }

        $this->assertDatabaseMissing('sites', ['url' => 'new.example.com']);
        $this->assertFalse(OMysql::databaseExists($created));
    }

    public function test_the_certificate_request_keeps_the_secret_out_of_arguments(): void
    {
        $site = $this->liveSite($this->user());
        $site->generate_ssl('owner@example.com');

        $run = $this->runner->only('create_ssl.sh');
        $this->assertSame(['APACHE_RELOAD_SECRET' => 'reload-secret-1'], $run['secrets']);
        $this->assertNotContains('reload-secret-1', $run['options']);
    }

    public function test_the_firewall_switch_works_and_keeps_the_secret_out_of_arguments(): void
    {
        $this->runner->results['toggle_security.sh'] = new ScriptResult(0, "MODSECURITY_SUCCESS\n");

        $this->actingAs($this->user(true))->postJson('/admin/security/toggle', ['security_status_sw' => 'off'])->assertOk();

        $run = $this->runner->only('toggle_security.sh');
        $this->assertSame(['-s' => 'off'], $run['options']);
        $this->assertSame(['APACHE_RELOAD_SECRET' => 'reload-secret-1'], $run['secrets']);
        $this->assertFalse($run['sudo']);
        $this->assertSame('off', \App\Models\Option::get_meta_value('security_status'));
    }

    public function test_a_switch_the_server_refused_is_not_shown_as_changed(): void
    {
        $this->runner->results['toggle_security.sh'] = new ScriptResult(0, "MODSECURITY_FAILED\n");

        $this->actingAs($this->user(true))->postJson('/admin/security/toggle', ['security_status_sw' => 'off'])->assertStatus(502);

        $this->assertSame('on', \App\Models\Option::get_meta_value('security_status'));
    }
}
