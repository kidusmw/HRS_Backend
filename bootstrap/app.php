<?php

use App\Http\Middleware\EnsureCurrentWriteAuthority;
use App\Http\Middleware\EnsureManagerHotel;
use App\Http\Middleware\EnsureVerifiedAccount;
use App\Http\Middleware\RoleMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'account.verified' => EnsureVerifiedAccount::class,
            'manager.hotel' => EnsureManagerHotel::class,
            'write.authority' => EnsureCurrentWriteAuthority::class,
        ]);

        $middleware->append(HandleCors::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
