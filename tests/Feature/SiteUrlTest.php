<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Site;
use App\Models\User;
use App\Services\ScriptRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeScriptRunner;
use Tests\Support\PanelTestCase;

/**
 * A site's folder is its URL without the dots, so two URLs can give the same folder. No feature
 * may start with a URL whose folder is Pete's own or another site's.
 */
class SiteUrlTest extends PanelTestCase
{
    private FakeScriptRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = new FakeScriptRunner();
        $this->app->instance(ScriptRunner::class, $this->runner);
        $this->withLicence();
    }

    public static function features(): array
    {
        return [
            'new WordPress'    => ['new', 'url'],
            'clone'            => ['clone', 'site_url'],
            'import WordPress' => ['import', 'url'],
            'restore'          => ['restore', 'backup_domain'],
            'new Laravel'      => ['laravel', 'url'],
        ];
    }

    private function start(string $feature, string $url, User $user, Site $own): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($user);

        if ($feature === 'restore') {
            $backup              = new Backup();
            $backup->site_id     = $own->id;
            $backup->user_id     = $own->user_id;
            $backup->name        = $own->name;
            $backup->url         = $own->url;
            $backup->schedulling = 'b1';
            $backup->file_name   = $own->name . '_b1.tar.gz';
            $backup->save();
        }

        return match ($feature) {
            'new'     => $this->postJson('/sites', ['url' => $url]),
            'clone'   => $this->postJson('/sites/clone', ['site_to_clone_id' => $own->id, 'site_url' => $url]),
            'import'  => $this->postJson('/wordpress-importer', ['url' => $url, 'big_file_route' => $this->archive()]),
            'restore' => $this->postJson('/backups/restore', ['backup_id' => $backup->id, 'backup_domain' => $url]),
            'laravel' => $this->postJson('/laravel-manager', ['action_name' => 'new_laravel', 'selected_version' => '11.*', 'laravel_url_visual' => $url]),
        };
    }

    private function archive(): string
    {
        File::put($this->root . '/site.tar.gz', 'archive');

        return $this->root . '/site.tar.gz';
    }

    #[DataProvider('features')]
    public function test_a_url_whose_folder_is_taken_is_refused(string $feature, string $field): void
    {
        $admin  = $this->user(true);
        $own    = $this->liveSite($admin, 'mine.example.com');
        $victim = $this->liveSite($this->user(), 'shop.example.com');

        foreach ([
            'Pe.te', 'pe.te', 'wwwl.og', 'phpmya.dmin',   // Pete's own folders
            'shopexample.com', 'SHOP.example.com', 'sho.pexample.com',          // another customer's folder
        ] as $url) {
            $this->start($feature, $url, $admin, $own)
                ->assertStatus(422)
                ->assertJsonValidationErrors($field, 'errors');
        }

        $this->assertSame([], $this->runner->scripts(), 'A script was started.');
        $this->assertSame([], $this->runner->background, 'A background job was started.');
        $this->assertSiteUntouched($victim);
    }

    public function test_a_line_break_is_not_part_of_a_domain(): void
    {
        foreach (["new.example.com\n", "new.example.com\nx", 'new.example.com/', 'https://new.example.com', '-a.com', 'a b.com', 'a;id.com'] as $url) {
            $this->assertTrue(\Illuminate\Support\Facades\Validator::make(['url' => $url], ['url' => [new \App\Rules\SiteUrl()]])->fails(), $url);
        }
    }

    public function test_a_free_url_still_works_everywhere(): void
    {
        $admin = $this->user(true);
        $own   = $this->liveSite($admin, 'mine.example.com');

        $this->start('new', 'one.example.com', $admin, $own)->assertSuccessful();
        $this->start('clone', 'two.example.com', $admin, $own)->assertStatus(202);
        $this->start('import', 'three.example.com', $admin, $own)->assertStatus(202);
        $this->start('restore', 'four.example.com', $admin, $own)->assertStatus(202);
        $this->start('laravel', 'five.example.com', $admin, $own)->assertCreated();

        $this->assertSame(['one.example.com'], array_column(array_column(array_filter($this->runner->runs, fn ($r) => $r['script'] === 'create.sh'), 'options'), '-u'));
        $this->assertSame(['bootstrap/run_clone.php', 'bootstrap/run_import.php', 'bootstrap/run_import.php'], array_column($this->runner->background, 'file'));
    }

    public function test_a_customer_cannot_import_a_file_of_the_panel(): void
    {
        $customer = $this->user();
        $folder   = base_path('backups/zz-test');
        File::ensureDirectoryExists($folder);
        File::put($folder . '/other.tar.gz', 'archive of another customer');
        symlink($folder . '/other.tar.gz', $this->root . '/link.tar.gz');

        try {
            foreach ([$folder . '/other.tar.gz', $this->root . '/link.tar.gz', base_path('.env')] as $path) {
                $this->actingAs($customer)
                    ->postJson('/wordpress-importer', ['url' => 'free.example.com', 'big_file_route' => $path])
                    ->assertStatus(422);
            }
            $this->assertSame([], $this->runner->background);

            // The admin may restore any archive by its path, and a customer their own upload.
            $this->actingAs($this->user(true))
                ->postJson('/wordpress-importer', ['url' => 'free.example.com', 'big_file_route' => $folder . '/other.tar.gz'])
                ->assertStatus(202);
            File::ensureDirectoryExists(storage_path('app/wordpress-imports'));
            File::put(storage_path('app/wordpress-imports/zz-test.tar.gz'), 'upload');
            $this->actingAs($customer)
                ->postJson('/wordpress-importer', ['url' => 'free2.example.com', 'big_file_route' => storage_path('app/wordpress-imports/zz-test.tar.gz')])
                ->assertStatus(202);
        } finally {
            File::deleteDirectory($folder);
            File::delete(storage_path('app/wordpress-imports/zz-test.tar.gz'));
        }
    }

    public function test_the_forbidden_urls_option_is_applied(): void
    {
        \App\Models\Option::create_or_update_meta('forbidden_urls', 'panel.example.com, other.example.com');
        $this->app->forgetInstance(\App\Services\PeteOption::class);
        \Illuminate\Support\Facades\Cache::flush();
        $this->withLicence();
        $admin = $this->user(true);

        $this->start('new', 'other.example.com', $admin, $this->liveSite($admin, 'mine.example.com'))->assertStatus(422);
    }
}
