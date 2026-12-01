<?php

use App\Http\Controllers\Auth\CheckLoginController;
use App\Http\Middleware\CheckForMaintenanceMode;
use App\Http\Middleware\StartSessionUnlessBearer;
use App\Http\Middleware\TrimStrings;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\LibrisServiceProvider;
use App\Providers\RouteServiceProvider;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        HorizonServiceProvider::class,
        RouteServiceProvider::class,
        LibrisServiceProvider::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            // nginx auth_request target for every library file. Registered outside the `web`
            // group on purpose: a bearer-token request (iOS app) must start no session and set
            // no cookie, and the group's ShareErrorsFromSession/VerifyCsrfToken need a session.
            // Cookie requests still get EncryptCookies + a normal session.
            Route::get('/auth/checkLogin', [CheckLoginController::class, 'checkLogin'])
                ->middleware([EncryptCookies::class, StartSessionUnlessBearer::class]);
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(AppServiceProvider::HOME);

        $middleware->append(CheckForMaintenanceMode::class);

        $middleware->throttleApi('60,1');

        $middleware->replace(Illuminate\Foundation\Http\Middleware\TrimStrings::class, TrimStrings::class);
        $middleware->replace(TrustProxies::class, App\Http\Middleware\TrustProxies::class);

        $middleware->alias([
            'bindings' => SubstituteBindings::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->expectsJson());
    })->create();
