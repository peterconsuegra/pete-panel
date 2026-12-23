<?php

namespace App\Models;

use App\Services\GitSource;
use App\Services\PeteOption;
use App\Services\OMysql;
use App\Services\ScriptResult;
use App\Services\ScriptRunner;

// Extending Site Model — migrated from peteconsuegra/laravel-manager-plugin
class LaravelSite extends Site
{
	// The class rename must not change the underlying table: the package's
	// class was named Site, so Eloquent resolved `sites`. Without this,
	// LaravelSite would resolve to the nonexistent `laravel_sites`.
	protected $table = 'sites';

	/** Exit code of create_laravel.sh: the files are there, but Composer failed. */
	public const COMPOSER_FAILED = 12;

	/** Seconds: Composer downloads the whole framework. */
	private const CREATE_TIMEOUT = 1800;

	public function set_laravel_url($site_id){
		$target_site = Site::findOrFail($site_id);
		$this->url = $this->name . '.' . $target_site->url;
	}

    public function delete_laravel(){

		$pete_options = new PeteOption();
	    $app_root = $pete_options->get_meta_value('app_root');

		// The app's own MySQL user: recorded by create_laravel(); older apps only
		// have it in their .env, so read it before the folder is removed.
		$db_user = $this->db_user;
		$env_file = $app_root . '/' . $this->name . '/.env';
		if(empty($db_user) && is_readable($env_file)
			&& preg_match('/^DB_USERNAME=(\S+)/m', (string) file_get_contents($env_file), $m))
			$db_user = $m[1];

		$result = app(ScriptRunner::class)->run('laravel-manager/delete_laravel.sh', [
			'-n' => $this->name,
			'-r' => $app_root,
		]);
		if(! $result->successful())
			throw new \RuntimeException('The site files could not be deleted: ' . $result->tail());

		if(! empty($this->db_name))
			OMysql::delete_database(env('DB_HOST'), $this->db_name);

		// Only users the Laravel Manager created (usr_…), never the panel's own.
		if(!empty($db_user) && str_starts_with((string) $db_user, 'usr_'))
			OMysql::drop_user((string) $db_user);
	}

	/**
	 * Create ("New") or import ("Import") the app and save the site.
	 *
	 * When the source cannot be fetched nothing is kept and the site is not saved. When Composer
	 * fails the files, the database and the site stay, so the user can read the log and fix the app.
	 */
    public function create_laravel(): ScriptResult {

		$this->requireFreeName();

		$pete_options = new PeteOption();
		$debug = env('PETE_DEBUG');

		//CREATE DATABASE
	    $db_name = "db_" . substr(str_shuffle("0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ"), 0, 10);
		$db_user = "usr_" . substr(str_shuffle("0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ"), 0, 10);
		$db_user_pass = bin2hex(random_bytes(12));
		OMysql::create_database($db_name);
        OMysql::create_user_and_grant($db_user, $db_user_pass, $db_name);

		$options = [
			'-r' => $pete_options->get_meta_value('app_root'),
			'-m' => $pete_options->get_meta_value('logs_route'),
			'-n' => $this->name,
			'-c' => $this->action_name,
			'-q' => $db_name,
			'-y' => $db_user,
			'-k' => $debug,
		];
		$secrets = ['PETE_SITE_DB_PASSWORD' => $db_user_pass];

		if ($this->action_name === 'Import') {
			// A login inside the URL (https://user:token@…) goes to Git through the environment.
			$full_url = (string) $this->wordpress_laravel_git;
			$git = GitSource::withoutLogin($full_url);
			if ($git['username'] !== '') {
				$secrets += [
					'PETE_GIT_REMOTE'   => $full_url,
					'PETE_GIT_USERNAME' => $git['username'],
					'PETE_GIT_PASSWORD' => $git['password'],
				];
				$options['-e'] = $git['host'];
				$this->wordpress_laravel_git = $git['url'];
			}
			$options['-g'] = $git['url'];
			$options['-b'] = $this->wordpress_laravel_git_branch;
		} else {
			$options['-o'] = $this->laravel_version;
		}

		$result = app(ScriptRunner::class)->run('laravel-manager/create_laravel.sh', $options, $secrets, [
			'COMPOSER_HOME'      => '/usr/local/bin/composer',
			'COMPOSER_CACHE_DIR' => '~/.composer/cache',
		], self::CREATE_TIMEOUT);

		if (! $result->successful() && $result->exitCode !== self::COMPOSER_FAILED) {
			OMysql::delete_database(env('DB_HOST'), $db_name);
			OMysql::drop_user($db_user);
			return $result;
		}

		$this->db_name = $db_name;
		$this->db_user = $db_user;
		$this->output = $this->output . "####### LARAVEL #######\n";
		$this->output .= $result->combined;
	   	$this->save();

		return $result;
	}

     public function create_config_file() {

        $pete_options = new PeteOption();

		$result = app(ScriptRunner::class)->run('laravel-manager/create_config_file.sh', [
			'-u' => $this->url,
			'-a' => $pete_options->get_meta_value('app_root'),
			'-n' => $this->name,
			'-z' => $pete_options->get_meta_value('logs_route'),
			'-s' => $pete_options->get_meta_value('server_conf'),
		]);

        $this->output .= $result->combined;
	   	$this->save();

		if(! $result->successful())
			throw new \RuntimeException('The Apache configuration could not be written: ' . $result->tail());
     }

}
