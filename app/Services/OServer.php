<?php

namespace App\Services;

use Log;
use App\Services\PeteOption;
use App\Services\ApacheReloader;

class OServer
{
	public static function refresh_opcache()
	{
		app(ScriptRunner::class)->run('refresh_opcache.sh', sudo: true);
	}

	/** @return array{0:string,1:?string} the server's SSH public key, or why it cannot be read */
	public static function readSshPublicKey(): array
    {
        $result = app(ScriptRunner::class)->run('get_ssh_pub_key.sh');
        $pub    = trim($result->output);

        if (! $result->successful()) {
            return ['', $result->tail() ?: 'Unable to read SSH public key.'];
        }

        return $pub === '' ? ['', 'SSH public key appears empty.'] : [$pub, null];
    }

	public static function print_security_report()
	{
		$copy = storage_path('logs/modsec_audit.log');
		if(file_exists($copy))
		    unlink($copy);

		app(ScriptRunner::class)->run('print_security_report.sh', ['-b' => base_path()], sudo: true);
	}

	public static function truncate_security_log(int $lines = 50000, ?int $bytes = null): void
	{
		app(ScriptRunner::class)->run(
			'truncate_modsec_log.sh',
			$bytes !== null ? ['-c' => $bytes] : ['-n' => $lines],
			sudo: true
		);
	}


    public static function reload_server() {
		
		$output = "";
		$pete_options = new PeteOption();	
		$os = $pete_options->get_meta_value('os');
		$debug = env('PETE_DEBUG');
		
		if($os == "docker"){
			if (ApacheReloader::graceful()) {
   				 // success
				 Log::info("reload success");
			} else {
    			// handle failure
				Log::info("reload failure");
			}
		}else{
			$output = shell_exec("sudo /etc/init.d/apache2 reload");
		}
		
		if($debug == "active")
			Log::info("Reload server: $output");
		
		return $output;
	}

    /** Firewall (ModSecurity) on or off. True when Apache confirmed the change. */
    public static function toggle_security(string $sw): bool
    {
		self::requireOnOff($sw);

		$result = app(ScriptRunner::class)->run('toggle_security.sh', ['-s' => $sw], [
			'APACHE_RELOAD_SECRET' => (string) env('APACHE_RELOAD_SECRET'),
		]);

		return $result->successful() && str_contains($result->output, 'MODSECURITY_SUCCESS');
	}

    public static function toggle_server_status(string $sw): bool
    {
		self::requireOnOff($sw);

		return app(ScriptRunner::class)->run('toggle_server_status.sh', [
			'-v' => (new PeteOption())->get_meta_value('server'),
			'-s' => $sw,
			'-b' => base_path(),
			'-k' => env('PETE_DEBUG'),
		])->successful();
	}

    public static function toggle_phpmyadmin(string $sw): bool
    {
		self::requireOnOff($sw);

		return app(ScriptRunner::class)->run('toggle_phpmyadmin.sh', [
			'-v' => (new PeteOption())->get_meta_value('server'),
			'-s' => $sw,
			'-k' => env('PETE_DEBUG'),
		], sudo: true)->successful();
	}

	private static function requireOnOff(string $sw): void
	{
		if (! in_array($sw, ['on', 'off'], true)) {
			throw new \InvalidArgumentException('A switch is on or off.');
		}
	}

}
