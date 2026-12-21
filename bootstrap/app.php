<?php

use App\Http\Middleware\EnsureActiveMembership;
use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\PrivateStoreResponse;
use App\Http\Middleware\RedirectAdmin;
use App\Http\Middleware\TrustForwardedProto;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->prepend(TrustForwardedProto::class);

        $middleware->web(append: [PrivateStoreResponse::class]);

        $middleware->alias([
            'active_member' => EnsureActiveMembership::class,
            'is_admin' => IsAdmin::class,
            'redirect_admin' => RedirectAdmin::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('notifications:prune-read')->daily();
        $schedule->command('memberships:notify-expiring')->hourly()->withoutOverlapping();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
