<?php

use App\Http\Controllers\Auth\CheckLoginController;
use App\Http\Controllers\WellKnown\AppleAppSiteAssociationController;
use App\Http\Middleware\CheckForMaintenanceMode;
use App\Http\Middleware\StartSessionUnlessBearer;
use App\Http\Middleware\TrimStrings;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\LibrisServiceProvider;
use App\Providers\RouteServiceProvider;
use Elastic\Elasticsearch\Exception\ServerResponseException;
use Elastic\Transport\Exception\NoNodeAvailableException;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Psr\Http\Client\NetworkExceptionInterface;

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
            // no cookie, and the web group's session-dependent middleware (ShareErrorsFromSession,
            // PreventRequestForgery) need a session.
            // Cookie requests still get EncryptCookies + a normal session.
            Route::get('/auth/checkLogin', [CheckLoginController::class, 'checkLogin'])
                ->middleware([EncryptCookies::class, StartSessionUnlessBearer::class]);

            // Apple's association file for Universal Links. Public and deliberately middleware-free:
            // no session, no cookie, no auth, no redirect (Apple's CDN refuses redirects).
            Route::get('/.well-known/apple-app-site-association', AppleAppSiteAssociationController::class);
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

        // An Elasticsearch outage (connection failure or a 5xx answer) is a 503 for the API only.
        // 4xx answers (ClientResponseException, e.g. a page beyond max_result_window) are left alone,
        // and the exception is still reported; web rendering is untouched.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            if ($e instanceof ServerResponseException
                || $e instanceof NoNodeAvailableException
                || $e instanceof NetworkExceptionInterface) {
                return response()->json([
                    'message' => 'Search is temporarily unavailable.',
                    'code' => 'index_unavailable',
                ], 503);
            }

            return null;
        });
    })->create();
