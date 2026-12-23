<?php

namespace Tests\Feature;

use App\Services\ScriptRunner;
use Tests\Support\FakeScriptRunner;
use Tests\Support\PanelTestCase;

/** A customer who asks for something that is not theirs gets a clean "no", and nothing runs. */
class DeniedRequestsTest extends PanelTestCase
{
    public function test_a_customer_cannot_touch_another_customers_site(): void
    {
        $runner = new FakeScriptRunner();
        $this->app->instance(ScriptRunner::class, $runner);
        $this->withLicence();
        $site     = $this->liveSite($this->user());
        $customer = $this->user();
        $this->actingAs($customer);

        $this->deleteJson("/sites/{$site->id}")->assertStatus(403);
        $this->delete("/sites/{$site->id}")->assertRedirect('/sites');
        $this->getJson("/sites/logs/{$site->id}")->assertStatus(403);
        $this->get("/sites/logs/{$site->id}")->assertRedirect('/sites');
        $this->postJson('/sites/clone', ['site_to_clone_id' => $site->id, 'site_url' => 'copy.example.com'])->assertStatus(403);
        $this->postJson('/backups', ['site_id' => $site->id, 'backup_label' => 'mine'])->assertStatus(403);

        $this->assertSame([], $runner->scripts());
        $this->assertSame([], $runner->background);
        $this->assertSiteUntouched($site);
    }

    public function test_a_customer_cannot_manage_plugins(): void
    {
        $this->withLicence();
        $this->actingAs($this->user());

        foreach (['PluginController@runPluginInstallScript', 'PluginController@runPluginUninstallScript', 'PluginController@runPluginUpdateScript'] as $action) {
            $route = collect(\Illuminate\Support\Facades\Route::getRoutes())->first(fn ($r) => str_ends_with((string) $r->getActionName(), $action));
            if ($route === null) {
                continue;
            }
            $this->json($route->methods()[0], '/' . $route->uri(), [])->assertStatus(403);
        }
    }
}
