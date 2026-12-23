<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Site;
use App\Models\User;
use App\Services\OMysql;
use App\Services\ScriptResult;
use App\Services\ScriptRunner;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeScriptRunner;
use Tests\Support\PanelTestCase;

/** Delete, back up and restore: only for the owner, and a failure is never reported as done. */
class DestructiveActionsTest extends PanelTestCase
{
    private function runner(): FakeScriptRunner
    {
        $runner = new FakeScriptRunner();
        $this->app->instance(ScriptRunner::class, $runner);

        return $runner;
    }

    private function backupOf(Site $site, User $owner): Backup
    {
        $backup              = new Backup();
        $backup->site_id     = $site->id;
        $backup->user_id     = $owner->id;
        $backup->name        = 'pete-test-' . bin2hex(random_bytes(4));
        $backup->url         = $site->url;
        $backup->schedulling = 'before-the-change';
        $backup->file_name   = 'copy.tar.gz';
        $backup->manual      = true;
        $backup->save();

        $folder = dirname($backup->get_backup_file());
        File::makeDirectory($folder, 0755, true);
        File::put($backup->get_backup_file(), 'archive');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($folder));

        return $backup;
    }

    public function test_an_owner_deletes_only_their_own_site(): void
    {
        $owner = $this->user();
        $site  = $this->liveSite($owner);
        $other = $this->liveSite($this->user(), 'shop.example.org');

        $this->actingAs($owner)->deleteJson("/sites/{$site->id}")->assertNoContent();

        $this->assertDatabaseMissing('sites', ['id' => $site->id]);
        $this->assertDirectoryDoesNotExist($this->folder($site));
        $this->assertFalse(OMysql::databaseExists($site->db_name));
        $this->assertSiteUntouched($other);
    }

    public function test_a_delete_that_fails_keeps_the_site_and_says_so(): void
    {
        $owner = $this->user();
        $site  = $this->liveSite($owner);
        $this->runner()->results['delete.sh'] = new ScriptResult(1, '', 'disk error');

        $this->actingAs($owner)->deleteJson("/sites/{$site->id}")->assertStatus(500);

        $this->assertSiteUntouched($site);
    }

    public function test_a_customer_cannot_use_another_customers_backup(): void
    {
        $runner = $this->runner();
        $this->withLicence();
        $owner  = $this->user();
        $backup = $this->backupOf($this->liveSite($owner), $owner);
        $this->actingAs($this->user());

        $this->deleteJson("/backups/{$backup->id}")->assertStatus(403);
        $this->getJson("/backups/{$backup->id}/download")->assertStatus(403);
        $this->postJson('/backups/restore', ['backup_id' => $backup->id, 'backup_domain' => 'copy.example.com'])->assertStatus(403);

        $this->assertSame([], $runner->background);
        $this->assertDatabaseHas('backups', ['id' => $backup->id]);
        $this->assertFileExists($backup->get_backup_file());
    }

    public function test_an_owner_restores_and_deletes_their_backup(): void
    {
        $runner = $this->runner();
        $this->withLicence();
        $owner  = $this->user();
        $backup = $this->backupOf($this->liveSite($owner), $owner);
        $this->actingAs($owner);

        $this->postJson('/backups/restore', ['backup_id' => $backup->id, 'backup_domain' => 'copy.example.com'])->assertStatus(202);
        $this->assertCount(1, $runner->background);
        $this->assertSame('bootstrap/run_import.php', $runner->background[0]['file']);
        $this->assertSame('copy.example.com', $runner->background[0]['options']['dest']);
        $this->assertSame($backup->get_backup_file(), $runner->background[0]['options']['template']);

        $this->deleteJson("/backups/{$backup->id}")->assertNoContent();
        $this->assertDatabaseMissing('backups', ['id' => $backup->id]);
        $this->assertFileDoesNotExist($backup->get_backup_file());
    }

    public function test_a_backup_file_that_cannot_be_deleted_is_not_forgotten(): void
    {
        $owner  = $this->user();
        $backup = $this->backupOf($this->liveSite($owner), $owner);
        File::swap(new class extends Filesystem {
            public function delete($paths)
            {
                return false;
            }
        });

        $this->actingAs($owner)->deleteJson("/backups/{$backup->id}")->assertStatus(500);

        $this->assertDatabaseHas('backups', ['id' => $backup->id]);
    }

    /** @dataProvider hostileLabels */
    public function test_a_backup_label_is_a_plain_word(string $label): void
    {
        $runner = $this->runner();
        $owner  = $this->user();
        $site   = $this->liveSite($owner);

        $this->actingAs($owner)->postJson('/backups', ['site_id' => $site->id, 'backup_label' => $label])
            ->assertStatus(422)->assertJsonValidationErrors('backup_label');

        $this->assertSame([], $runner->background);
    }

    public static function hostileLabels(): array
    {
        return [['../../index'], ['a;id'], ['$(id)'], ['a b'], ["a'b"], ['']];
    }

    public function test_a_backup_that_fails_is_not_listed(): void
    {
        $site = $this->liveSite($this->user());
        $this->runner()->results['backup.sh'] = new ScriptResult(2, '', 'No space left on device');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory(base_path("operations/backups/{$site->name}")));

        try {
            $site->create_backup('nightly');
            $this->fail('The backup should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No space left on device', $e->getMessage());
        }

        $this->assertDatabaseMissing('backups', ['site_id' => $site->id]);
    }
}
