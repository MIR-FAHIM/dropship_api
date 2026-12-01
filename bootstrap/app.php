<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\ApiTokenAuth;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {

$middleware->alias([
    'token' => ApiTokenAuth::class,
    'admin' => \App\Http\Middleware\AdminAccess::class,
    'partner.auth' => \App\Http\Middleware\PartnerApiAuth::class,
    // Failed wallet recharge / advance payment requests -> payment_error_logs
    'log.payment' => \App\Http\Middleware\LogPaymentErrors::class,
]);
$middleware->web(append: [
    ApiTokenAuth::class,
]);
$middleware->api(append: [
    ApiTokenAuth::class,
]);
        
       // $middleware->append(ApiTokenAuth::class);
   
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
