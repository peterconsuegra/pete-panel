<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PanelTestCase;

class LaravelManagerAccessTest extends PanelTestCase
{
    public static function endpoints(): array
    {
        return [
            'list'         => ['GET', '/laravel-manager'],
            'form'         => ['GET', '/laravel-manager/create'],
            'create'       => ['POST', '/laravel-manager'],
            'logs'         => ['GET', '/laravel-manager/logs/{site}'],
            'delete'       => ['POST', '/laravel-manager/delete'],
            'generate SSL' => ['POST', '/laravel-manager/generate-ssl'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_a_non_admin_gets_403_and_nothing_happens(string $method, string $uri): void
    {
        $site = $this->liveSite($this->user(true), 'app.example.com', 'Laravel');
        $uri  = str_replace('{site}', (string) $site->id, $uri);

        $this->actingAs($this->user());

        $this->call($method, $uri, ['site_id' => $site->id])->assertStatus(403);
        $this->json($method, $uri, ['site_id' => $site->id])->assertStatus(403);
        $this->assertSiteUntouched($site);
    }

    public function test_a_non_admin_cannot_delete_a_wordpress_site_through_the_laravel_manager(): void
    {
        $site = $this->liveSite($this->user(true));

        $response = $this->actingAs($this->user())
            ->postJson('/laravel-manager/delete', ['site_id' => $site->id]);

        $this->assertSiteUntouched($site);
        $response->assertStatus(403);
    }

    public function test_a_visitor_is_sent_to_the_login(): void
    {
        $this->get('/laravel-manager')->assertRedirect('/login');
        $this->postJson('/laravel-manager/delete', ['site_id' => 1])->assertStatus(401);
    }

    public function test_an_admin_gets_404_for_a_wordpress_site_and_it_stays(): void
    {
        $admin = $this->user(true);
        $site  = $this->liveSite($admin);
        $this->actingAs($admin);

        $this->post('/laravel-manager/delete', ['site_id' => $site->id])->assertStatus(404);
        $this->postJson('/laravel-manager/generate-ssl', ['site_id' => $site->id])->assertStatus(404);
        $this->get('/laravel-manager/logs/' . $site->id)->assertStatus(404);

        $this->assertSiteUntouched($site);
        $this->assertFalse((bool) $site->fresh()->ssl);
    }

    public function test_an_admin_still_uses_the_laravel_manager(): void
    {
        $admin = $this->user(true);
        $site  = $this->liveSite($admin, 'app.example.com', 'Laravel');
        $this->actingAs($admin);

        $this->get('/laravel-manager')->assertOk()->assertSee('app.example.com');
        $this->get('/laravel-manager/create')->assertOk()->assertSee('Repository URL');
        $this->get('/laravel-manager/logs/' . $site->id)->assertOk();

        $this->post('/laravel-manager/delete', ['site_id' => $site->id])->assertRedirect();
        $this->assertDatabaseMissing('sites', ['id' => $site->id]);
        $this->assertDirectoryDoesNotExist($this->folder($site));
    }

    public function test_the_menu_shows_laravel_sites_to_admins_only(): void
    {
        $this->actingAs($this->user(true))->get('/sites')->assertOk()->assertSee('Laravel Sites');
        $this->actingAs($this->user())->get('/sites')->assertOk()->assertDontSee('Laravel Sites');
    }
}
