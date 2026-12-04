<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class ApacheReloader
{
    public static function graceful(): bool
    {
        $http = null;

        try {
            $resp = Http::withHeaders([
                        'X-Reload-Secret' => env('APACHE_RELOAD_SECRET'),
                    ])->get(env('APACHE_RELOAD_URL'));     // ← GET, not post

            $http = $resp->status();
            $ok   = $resp->ok() && trim($resp->body()) === 'Reloaded';
        } catch (Throwable $e) {
            $ok = false;
        }

        // A failed reload leaves new or changed vhosts unloaded: the sites
        // page then warns the admin, with the command that fixes it.
        DockerStack::recordReload($ok, $http);

        return $ok;
    }
}
