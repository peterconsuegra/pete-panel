# Pete Panel

Laravel 10 control panel for WordPress and Laravel sites. It runs inside the PHP container of
[wp-pete-docker](https://github.com/peterconsuegra/wp-pete-docker), as `www-data`, from
`/var/www/html/Pete`. The sites it manages are its sibling folders in `/var/www/html`.

## Rules

1. **No shell commands built from strings.** Run scripts with `app(ScriptRunner::class)->run('x.sh', ['-n' => $name])`:
   arguments are an array, and secrets go in the third parameter, never in an argument or a log.
   In `scripts/`: quote every variable, put `--` before paths, and call `pete_require_site` before deleting anything.
2. **A permission check on every site action**, in the controller, before anything else:
   `Gate::allows('sites.manage', $site)`, `Gate::allows('backups.manage', $backup)` or `user.admin`.
   The Laravel Manager and everything under Admin are for administrators only.
3. **Validate a new URL with `App\Rules\SiteUrl`**: it also refuses a URL whose folder name is taken. Git
   repositories and branches go through `App\Services\GitSource`.
4. **Never run `php artisan config:cache`.** Pete reads `env()` while it runs; with cached configuration those
   values become empty.
5. **A failed script is a failed request.** Check `$result->successful()` and keep the site's row until its files are gone.
6. **No production writes without the owner's approval.** That includes pushing: see Releases.
7. The panel has no root. The only command `www-data` may run with sudo is `/usr/local/sbin/pete-modsec-log`.
   Anything that needs root belongs in the Docker stack, not here.

## Architecture

- `app/Http/Controllers`: validate, authorize, then call a model or service. Slow work (create a backup, clone,
  import, restore) starts `bootstrap/run_*.php` in the background; the page polls a JSON status file in `storage/app/*-jobs`.
- `app/Models/Site.php`, `Backup.php`: create, clone, import, export and delete a WordPress site.
- `app/Services`: `ScriptRunner` (processes), `OMysql` (databases and their users), `OServer` (Apache vhosts), `ApacheReloader`
  (asks the Apache container over HTTP, with `APACHE_RELOAD_SECRET`), `DockerStack` (warns when the stack is older than
  `REQUIRED_VERSION`), `PeteService` (licence, updates).
- `scripts/`: Bash. `scripts/lib.sh` has the shared guards; `scripts/laravel-manager/` handles Laravel sites.
- `mod_sec_report/`: Python report of the firewall log. It uses the server's `python3-jinja2`; escape stays on.
- Settings live in the `options` table (`PeteOption`), secrets in `.env`.
- `composer.json` is generated from `composer_original.json` at install time and ignored by Git: edit the original.

## Tests

They create and delete sites and databases, so they refuse a database whose name does not contain `test`. Never point
them at a panel in use. In a throwaway container, with an empty MariaDB and the `DB_*` variables of
`.github/workflows/tests.yml`:

```bash
bash tests/ci.sh                                   # installs the test packages, migrates, runs everything
vendor/bin/phpunit tests/Feature/SiteUrlTest.php   # afterwards, one file
shellcheck -x -S warning -e SC2034,SC2213,SC2220 scripts/*.sh tests/*.sh
```

- `Tests\Support\PanelTestCase` gives each test its own web root; `FakeScriptRunner` records scripts instead of running them.
- A change to site creation, import, export, clone, backup or delete also needs a run on a disposable Docker stack: unit
  tests do not cover PHP-FPM, Apache or real archives.

## Releases

1. Entry in `changelog.txt`, commit on `main`, tag `15.x`.
2. **The newest tag is what new installs get at once** (the installer checks it out). Pushing a tag is a release: ask the owner first.
   Installed panels hear about it only when `https://deploypete.com/wp-json/pete/v1/latest-version` names the new version.
3. A server updates itself with `git checkout tags/15.x` as `www-data` (`PeteService::runUpdateScript`). So `www-data` must own the
   panel's files, and a release may not need a new container. If it does, raise `DockerStack::REQUIRED_VERSION`, keep the
   feature working on the old stack, and push the panel tag before the stack.
4. Both repositories are public. Do not describe an unfixed vulnerability in a branch name, commit, issue or pull request.
