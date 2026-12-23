<?php

namespace Tests\Support;

use App\Models\Option;
use App\Models\Site;
use App\Models\User;
use App\Services\OMysql;
use App\Services\PeteOption;
use App\Services\PeteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Base for tests that act on sites. Each test gets its own web root in the temp folder, so a
 * script that does run can only touch throwaway files.
 *
 * Needs a migrated test database (see tests/prepare-database.php).
 */
abstract class PanelTestCase extends TestCase
{
    use DatabaseTransactions;

    protected string $root;

    /** @var string[] databases created by a test, dropped afterwards */
    private array $databases = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! str_contains((string) config('database.connections.mysql.database'), 'test')) {
            $this->fail('These tests create and delete sites: point DB_DATABASE at a test database.');
        }

        $this->root = sys_get_temp_dir() . '/pete-test-' . bin2hex(random_bytes(6));
        File::makeDirectory($this->root . '/sites-available', 0755, true);
        File::makeDirectory($this->root . '/www/wwwlog', 0755, true);

        foreach ([
            'os'              => 'docker',
            'os_version'      => 'bionic',
            'os_distribution' => 'ubuntu',
            'server'          => 'apache',
            'server_version'  => '24',
            'environment'     => 'production',
            'app_root'        => $this->root . '/www',
            'logs_route'      => $this->root . '/www/wwwlog',
            'server_conf'     => $this->root . '/sites-available',
            'security_status' => 'on',
        ] as $name => $value) {
            Option::create_or_update_meta($name, $value);
        }

        // Both singletons keep the options they read at boot.
        $this->app->forgetInstance(PeteOption::class);
        $this->app->forgetInstance(PeteService::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->databases as $name) {
            OMysql::delete_database('db', $name);
        }
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    /** As on a server with a licence: any number of sites, and the importer open. */
    protected function withLicence(): void
    {
        $this->app->instance(PeteService::class, new class extends PeteService {
            public function renewLicenseIfNeeded(): void
            {
            }

            public function checkPeteLicense(): string
            {
                return 'YES';
            }
        });
    }

    protected function user(bool $admin = false): User
    {
        return User::create([
            'name'     => $admin ? 'Admin' : 'Customer',
            'email'    => uniqid('u', true) . '@example.com',
            'password' => bcrypt('secret-password'),
            'admin'    => $admin,
        ]);
    }

    /** A site with a real folder and a real database, so a test can prove both survived. */
    protected function liveSite(User $owner, string $url = 'shop.example.com', string $app = 'WordPress'): Site
    {
        $site           = new Site();
        $site->user_id  = $owner->id;
        $site->url      = $url;
        $site->app_name = $app;
        $site->db_name  = 'db_test_' . bin2hex(random_bytes(6));
        $site->set_project_name($url);
        $site->save();

        File::makeDirectory($this->folder($site) . '/wp-content', 0755, true);
        File::put($this->folder($site) . '/index.php', '<?php // live site');
        OMysql::create_database($site->db_name);
        $this->databases[] = $site->db_name;

        return $site;
    }

    protected function folder(Site $site): string
    {
        return $this->root . '/www/' . $site->name;
    }

    protected function assertSiteUntouched(Site $site): void
    {
        $this->assertDatabaseHas('sites', ['id' => $site->id]);
        $this->assertFileExists($this->folder($site) . '/index.php', 'The site folder was deleted.');
        $this->assertTrue(OMysql::databaseExists($site->db_name), 'The site database was dropped.');
    }
}
