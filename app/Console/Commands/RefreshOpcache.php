<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\OServer;

class RefreshOpcache extends Command
{
    protected $signature = 'opcache:refresh';

    protected $description = 'Refresh PHP-FPM OPcache (reload FPM or hit a protected HTTP endpoint).';

    public function handle()
    {
        OServer::refresh_opcache();
    }
}
