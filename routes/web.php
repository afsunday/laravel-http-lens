<?php

use Afsunday\HttpLens\Http\Controllers\HttpLensController;
use Illuminate\Support\Facades\Route;

Route::group([
    'prefix' => config('httplens.dashboard.prefix', 'httplens'),
    'middleware' => config('httplens.dashboard.middleware', ['web']),
], function () {
    Route::get('/', [HttpLensController::class, 'index'])->name('httplens.dashboard.index');
    Route::get('/analytics', [HttpLensController::class, 'index'])->name('httplens.dashboard.analytics');
    Route::get('/logs', [HttpLensController::class, 'index'])->name('httplens.dashboard.logs.index');
    Route::get('/assets/apexcharts.min.js', [HttpLensController::class, 'chartScript'])->name('httplens.dashboard.chart-script');
    Route::get('/logs/{log}', [HttpLensController::class, 'show'])->whereNumber('log')->name('httplens.dashboard.logs.show');
});
