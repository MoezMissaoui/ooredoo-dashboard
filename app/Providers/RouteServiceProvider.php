<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Rubrique Ooredoo Privilèges : blocs calculés en direct sur la base source (prélèvements du
        // matin, usage, contrôles de la migration). Chaque période ou minute nouvelle relance des
        // requêtes sur la source : le nombre d'appels est limité par compte, sans toucher aux blocs
        // lus dans les tables de la nuit.
        RateLimiter::for('op-direct', function (Request $request) {
            $limite = max(1, (int) config('ooredoo_privileges.limite_direct_par_minute', 60));

            return Limit::perMinute($limite)
                ->by('op-direct:'.($request->user()?->getAuthIdentifier() ?: $request->ip()))
                ->response(function (Request $request, array $headers) {
                    return response()->json(
                        ['message' => 'Trop de demandes à la suite. Patientez un instant, puis réessayez.'],
                        429,
                        $headers,
                        JSON_UNESCAPED_UNICODE
                    )->header('Cache-Control', 'no-store, private');
                });
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
