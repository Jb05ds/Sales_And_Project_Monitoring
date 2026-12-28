<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\AnalyticsController;

Route::get('/', function () {
    return view('app');
});

Route::post('/api/login', [AuthController::class, 'login']);

Route::middleware('auth')->group(function () {
    Route::get('/api/user', [AuthController::class, 'user']);
    Route::post('/api/logout', [AuthController::class, 'logout']);
    Route::get('/api/dashboard', [ProjectController::class, 'dashboard']);
    Route::get('/api/projects', [ProjectController::class, 'index']);
    Route::post('/api/projects', [ProjectController::class, 'store']);
    Route::get('/api/projects/{project}', [ProjectController::class, 'show']);
    Route::put('/api/projects/{project}', [ProjectController::class, 'update']);
    Route::post('/api/projects/{project}/approve', [ProjectController::class, 'approve']);
    Route::post('/api/projects/{project}/reject', [ProjectController::class, 'reject']);
    Route::put('/api/monthly-target', [ProjectController::class, 'updateTarget']);
    Route::get('/api/reports', [ReportController::class, 'index']);
    Route::get('/api/reports/export', [ReportController::class, 'export']);
    Route::get('/api/analytics', [AnalyticsController::class, 'index']);
});
