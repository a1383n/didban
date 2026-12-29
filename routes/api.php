<?php

use App\Http\Controllers\FleetController;
use App\Http\Controllers\MetricsController;
use App\Http\Middleware\AgentPayload;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/agents')->middleware([AgentPayload::class, 'throttle:240,1'])->controller(FleetController::class)->group(function (): void {
    Route::post('enroll', 'enroll');
    Route::post('heartbeat', 'heartbeat');
    Route::post('jobs/claim', 'claim');
    Route::post('results', 'results');
    Route::get('config', 'heartbeat');
});
Route::get('ready', [MetricsController::class, 'ready'])->middleware('throttle:60,1');
Route::get('metrics', [MetricsController::class, 'metrics'])->middleware('throttle:30,1');
