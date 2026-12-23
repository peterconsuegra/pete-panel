<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot(): void
    {
        parent::boot();

        // 5 attempts per minute per (ip + email). Burst-friendly but strict.
        RateLimiter::for('login', function (Request $request) {
            $key = sprintf('login:%s|%s', $request->ip(), mb_strtolower($request->input('email', '')));
            return [
                // This limit stops the 6th try before LoginController can count it as a lockout, so it
                // raises the administrators' alert itself.
                Limit::perMinute(5)->by($key)->response(function (Request $request, array $headers) {
                    event(new Lockout($request));

                    throw new ThrottleRequestsException('Too Many Attempts.', null, $headers);
                }),
                // Many emails from one IP (password spraying)
                Limit::perHour(60)->by('login-ip:' . $request->ip()),
            ];
        });

        // The two-factor code step: 5 tries a minute per IP (the step itself
        // also sends the user back to the password after 5 wrong codes).
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by('two-factor:' . $request->ip());
        });
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapApiRoutes();

        $this->mapWebRoutes();

        //
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        Route::middleware('web')
             ->namespace($this->namespace)
             ->group(base_path('routes/web.php'));
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
		
        Route::prefix('api')
             ->middleware('api')
             ->namespace($this->namespace)
             ->group(base_path('routes/api.php'));
    }
}
