<?php

use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FarmerClaimController;
use App\Http\Controllers\FieldController;
use App\Http\Controllers\GuidanceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\MarketController;
use App\Http\Controllers\OversightController;
use App\Http\Controllers\ScanController;
use App\Http\Middleware\RefreshTokenExpiry;
use Illuminate\Support\Facades\Route;

Route::get('/health/live', [HealthController::class, 'live']);
Route::get('/health', [HealthController::class, 'show'])->middleware('throttle:60,1');

Route::get('/auth/config', [AuthController::class, 'config']);
Route::get('/districts', [AuthController::class, 'districts']);

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/demo/{role}', [AuthController::class, 'demo'])->whereAlpha('role');
});

Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/claims', [FarmerClaimController::class, 'index']);
    Route::post('/claims/{claim}/approve', [FarmerClaimController::class, 'approve']);
    Route::post('/claims/{claim}/decline', [FarmerClaimController::class, 'decline']);

    Route::get('/catalog', [DashboardController::class, 'catalog']);
    Route::get('/dashboard/farm', [DashboardController::class, 'farm']);
    Route::get('/dashboard/officer', [DashboardController::class, 'officer']);
    Route::get('/dashboard/agent', [DashboardController::class, 'agent']);
    Route::get('/dashboard/national', [OversightController::class, 'national']);
    Route::post('/agent/farmers', [DashboardController::class, 'addFarmer']);

    Route::get('/map/tiles/{style}/{z}/{x}/{y}', [MapController::class, 'tile'])
        ->whereIn('style', ['satellite', 'light', 'dark', 'labels'])
        ->whereNumber(['z', 'x', 'y'])
        ->middleware('throttle:tiles');
    Route::get('/map/search', [MapController::class, 'search'])->middleware('throttle:map-search');
    Route::post('/map/route', [MapController::class, 'route'])->middleware('throttle:map-route');

    Route::get('/fields', [FieldController::class, 'index']);
    Route::post('/fields', [FieldController::class, 'store']);
    Route::get('/fields/{field}', [FieldController::class, 'show']);
    Route::patch('/fields/{field}', [FieldController::class, 'update']);
    Route::delete('/fields/{field}', [FieldController::class, 'destroy']);
    Route::post('/fields/{field}/plant', [FieldController::class, 'plant']);
    Route::patch('/cycles/{cycle}', [FieldController::class, 'updateCycle']);
    Route::delete('/cycles/{cycle}', [FieldController::class, 'destroyCycle']);
    Route::post('/cycles/{cycle}/harvest', [FieldController::class, 'harvest']);

    Route::post('/fields/{field}/scans', [ScanController::class, 'store'])->middleware('throttle:scans');
    Route::get('/scans/queue', [ScanController::class, 'queue']);
    Route::post('/scans/{scan}/review', [ScanController::class, 'review']);
    Route::get('/scans/history', [AuditController::class, 'history']);
    Route::get('/scans/{scan}/trail', [AuditController::class, 'trail']);

    Route::get('/audit', [AuditController::class, 'index']);
    Route::get('/audit/export', [AuditController::class, 'export']);
    Route::get('/audit/verify', [AuditController::class, 'verify']);
    Route::get('/audit/me', [AuditController::class, 'mine']);
    Route::get('/officers/{officer}/performance', [AuditController::class, 'performance']);

    Route::get('/guidance', [GuidanceController::class, 'index']);
    Route::post('/fields/{field}/guidance', [GuidanceController::class, 'store']);
    Route::post('/guidance/{guidance}/done', [GuidanceController::class, 'done']);

    Route::get('/market', [MarketController::class, 'board']);
    Route::post('/listings', [MarketController::class, 'storeListing']);
    Route::post('/listings/{listing}/close', [MarketController::class, 'closeListing']);
    Route::post('/listings/{listing}/bid', [MarketController::class, 'bid']);
    Route::post('/buy-posts', [MarketController::class, 'storeBuyPost']);
    Route::post('/buy-posts/{post}/close', [MarketController::class, 'closeBuyPost']);
    Route::post('/buy-posts/{post}/offer', [MarketController::class, 'sellToPost']);
    Route::post('/offers/{offer}/counter', [MarketController::class, 'counter']);
    Route::post('/offers/{offer}/accept', [MarketController::class, 'accept']);
    Route::post('/offers/{offer}/reject', [MarketController::class, 'reject']);
});

// WS4 — real data & reach: prices, consent (PDPO 2025), alerts, NDVI.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/prices', [\App\Http\Controllers\PriceController::class, 'index']);
    Route::get('/consents', [\App\Http\Controllers\ConsentController::class, 'index']);
    Route::post('/consents', [\App\Http\Controllers\ConsentController::class, 'store']);
    Route::post('/me/delete-request', [\App\Http\Controllers\ConsentController::class, 'deleteRequest'])->middleware('throttle:auth');
    Route::get('/alerts', [\App\Http\Controllers\AlertController::class, 'index']);
    Route::get('/fields/{field}/ndvi', [\App\Http\Controllers\NdviController::class, 'show']);
});

// Krishi Passport: the farmer's consented, verifiable farm record.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/passport', [\App\Http\Controllers\PassportController::class, 'show']);
    Route::post('/passport/shares', [\App\Http\Controllers\PassportController::class, 'store'])->middleware('throttle:20,1');
    Route::post('/passport/shares/{share}/revoke', [\App\Http\Controllers\PassportController::class, 'revoke']);
});
// Public, read-only, rate-limited: what a lender or insurer opens from the farmer's link.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/passport/v/{token}.json', [\App\Http\Controllers\PassportController::class, 'publicJson'])->where('token', '[A-Za-z0-9]{32,128}');
    Route::get('/passport/v/{token}', [\App\Http\Controllers\PassportController::class, 'publicShow'])->where('token', '[A-Za-z0-9]{32,128}');
    Route::post('/passport/verify', [\App\Http\Controllers\PassportController::class, 'verify']);
});

// Krishi Bondhu — the Bangla farm assistant, and the questions it sends to district officers.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::post('/assistant/ask', [\App\Http\Controllers\AssistantController::class, 'ask'])->middleware('throttle:30,60,assistant-ask');
    Route::get('/assistant/history', [\App\Http\Controllers\AssistantController::class, 'history']);
    Route::post('/assistant/{message}/escalate', [\App\Http\Controllers\AssistantController::class, 'escalate'])->middleware('throttle:30,60,assistant-escalate');
    Route::get('/officer/questions', [\App\Http\Controllers\OfficerQuestionController::class, 'index']);
    Route::post('/officer/questions/{question}/answer', [\App\Http\Controllers\OfficerQuestionController::class, 'answer']);
});

// Outbreak Radar: disease clusters from verified scans, district risk forecast, farmer warnings.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/outbreaks', [\App\Http\Controllers\OutbreakController::class, 'index']);
    Route::get('/outbreaks/risk', [\App\Http\Controllers\OutbreakController::class, 'risk']);
    Route::get('/outbreaks/nearby', [\App\Http\Controllers\OutbreakController::class, 'nearby']);
    Route::get('/outbreaks/{outbreak}', [\App\Http\Controllers\OutbreakController::class, 'show'])->whereNumber('outbreak');
});

// Disaster Shield — declared disasters, 2-tap damage reports, officer verification, relief exports.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/disasters', [\App\Http\Controllers\DisasterController::class, 'index']);
    Route::post('/disasters', [\App\Http\Controllers\DisasterController::class, 'store']);
    Route::get('/disasters/{disaster}', [\App\Http\Controllers\DisasterController::class, 'show'])->whereNumber('disaster');
    Route::post('/disasters/{disaster}/activate', [\App\Http\Controllers\DisasterController::class, 'activate'])->whereNumber('disaster');
    Route::post('/disasters/{disaster}/close', [\App\Http\Controllers\DisasterController::class, 'close'])->whereNumber('disaster');
    Route::get('/disasters/{disaster}/summary', [\App\Http\Controllers\DisasterController::class, 'summary'])->whereNumber('disaster');
    Route::get('/disasters/{disaster}/export.csv', [\App\Http\Controllers\DisasterController::class, 'exportCsv'])->whereNumber('disaster');
    Route::get('/disasters/{disaster}/report', [\App\Http\Controllers\DisasterController::class, 'report'])->whereNumber('disaster');
    Route::post('/disasters/{disaster}/reports', [\App\Http\Controllers\DamageReportController::class, 'store'])->whereNumber('disaster')->middleware('throttle:20,1');
    Route::get('/damage-reports', [\App\Http\Controllers\DamageReportController::class, 'index']);
    Route::post('/damage-reports/{report}/verify', [\App\Http\Controllers\DamageReportController::class, 'verify'])->whereNumber('report');
    Route::get('/damage-reports/{report}/photos/{index}', [\App\Http\Controllers\DamageReportController::class, 'photo'])->whereNumber(['report', 'index']);
    Route::get('/damage-reports/{report}/voice', [\App\Http\Controllers\DamageReportController::class, 'voice'])->whereNumber('report');
});
