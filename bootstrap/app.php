<?php

use App\Http\Problem;
use App\Uploads\Refusal;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Support\Facades\Route;

// No sessions or cookies anywhere, so the application needs no APP_KEY.
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: fn () => Route::group([], __DIR__.'/../routes/demo.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel's defaults are for forms. They look into the body, refuse large ones, and
        // allow requests from any other web site.
        $middleware->use([InvokeDeferredCallbacks::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(Refusal::class);
        $exceptions->render(fn (Throwable $e) => Problem::from($e)->toResponse());
    })->create();
