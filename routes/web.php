<?php

use App\Http\Controllers\ConsoleController;
use App\Http\Controllers\OperationsController;
use App\Http\Middleware\AuditOperations;
use Illuminate\Support\Facades\Route;

Route::controller(ConsoleController::class)->group(function (): void {
    Route::get('/', 'index')->name('home');
    Route::get('/status', 'status')->name('status');
    Route::get('/status/{slug}', 'status')->name('publicPage');
    Route::post('/login', 'login')->middleware('throttle:login')->name('login');
    Route::post('/register', 'register')->middleware('throttle:3,1')->name('register');
    Route::post('/logout', 'logout')->middleware('auth')->name('logout');
    Route::middleware(['auth', AuditOperations::class])->group(function (): void {
        Route::post('/agents', 'invite')->name('invite');
        Route::post('/monitors', 'create')->name('createMonitor');
        Route::post('/actions/{operation}/{id}', 'manage')->whereNumber('id')->name('manage');
        Route::controller(OperationsController::class)->group(function (): void {
            foreach (['channel', 'window', 'page', 'account', 'settings'] as $action) {
                Route::post('/operations/'.$action, $action)->name('save'.ucfirst($action));
            }
            Route::post('/operations/{operation}/{id}', 'operate')->whereNumber('id')->name('operate');
        });
    });
});
