<?php

use App\Http\Controllers\AlertController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BroadcastController;
use App\Http\Controllers\ConsentController;
use App\Http\Controllers\DamageReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DisasterController;
use App\Http\Controllers\FarmerClaimController;
use App\Http\Controllers\FertilizerController;
use App\Http\Controllers\FieldController;
use App\Http\Controllers\GuidanceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\IncentiveController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\MarketController;
use App\Http\Controllers\NdviController;
use App\Http\Controllers\OfficerQuestionController;
use App\Http\Controllers\OutbreakController;
use App\Http\Controllers\OversightController;
use App\Http\Controllers\PassportController;
use App\Http\Controllers\PriceController;
use App\Http\Controllers\ScanController;
use App\Http\Middleware\RefreshTokenExpiry;
use Illuminate\Support\Facades\Route;

Route::get('/health/live', [HealthController::class, 'live']);

// Private scan photos. No bearer token (an <img> cannot send one): the short-lived signed URL is the permission.
Route::get('/scans/{scan}/photos/{photo}', [ScanController::class, 'photo'])
    ->whereNumber(['scan', 'photo'])->middleware(['signed:relative', 'throttle:120,1'])->name('scans.photo');
Route::get('/health', [HealthController::class, 'show'])->middleware('throttle:60,1');

Route::get('/auth/config', [AuthController::class, 'config']);
Route::get('/districts', [AuthController::class, 'districts']);

Route::middleware('throttle:auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/otp', [AuthController::class, 'requestOtp']);
    Route::post('/auth/otp/verify', [AuthController::class, 'verifyOtp']);
    Route::post('/auth/password/reset', [AuthController::class, 'resetPassword']);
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
    Route::get('/fertilizer', [FertilizerController::class, 'plan']);
    Route::get('/ledger', [LedgerController::class, 'index']);
    Route::post('/ledger', [LedgerController::class, 'store'])->middleware('throttle:60,1');
    Route::delete('/ledger/{entry}', [LedgerController::class, 'destroy'])->whereNumber('entry');
    Route::get('/incentives', [IncentiveController::class, 'index']);
    Route::post('/incentives', [IncentiveController::class, 'store']);
    Route::get('/incentives/{program}', [IncentiveController::class, 'show'])->whereNumber('program');
    Route::get('/incentives/{program}/export.csv', [IncentiveController::class, 'export'])->whereNumber('program');
    Route::post('/incentives/{program}/decide', [IncentiveController::class, 'decide'])->whereNumber('program');
    Route::post('/incentive-beneficiaries/{beneficiary}/code', [IncentiveController::class, 'sendCode'])->whereNumber('beneficiary')->middleware('throttle:30,1');
    Route::post('/incentive-beneficiaries/{beneficiary}/distribute', [IncentiveController::class, 'distribute'])->whereNumber('beneficiary')->middleware('throttle:30,1');
    Route::get('/broadcasts', [BroadcastController::class, 'index']);
    Route::post('/broadcasts/preview', [BroadcastController::class, 'preview']);
    Route::post('/broadcasts', [BroadcastController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/scans/queue', [ScanController::class, 'queue']);
    Route::post('/scans/{scan}/review', [ScanController::class, 'review']);
    Route::get('/scans/{scan}/draft', [ScanController::class, 'draft'])->whereNumber('scan');
    Route::get('/scans/history', [AuditController::class, 'history']);
    Route::get('/scans/{scan}/trail', [AuditController::class, 'trail']);
    Route::get('/scans/{scan}', [ScanController::class, 'show'])->whereNumber('scan');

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
    Route::get('/prices', [PriceController::class, 'index']);
    Route::get('/consents', [ConsentController::class, 'index']);
    Route::post('/consents', [ConsentController::class, 'store']);
    Route::post('/me/delete-request', [ConsentController::class, 'deleteRequest'])->middleware('throttle:auth');
    Route::get('/alerts', [AlertController::class, 'index']);
    Route::get('/fields/{field}/ndvi', [NdviController::class, 'show']);
});

// Krishi Passport: the farmer's consented, verifiable farm record.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/passport', [PassportController::class, 'show']);
    Route::post('/passport/shares', [PassportController::class, 'store'])->middleware('throttle:20,1');
    Route::post('/passport/shares/{share}/revoke', [PassportController::class, 'revoke']);
});
// Public, read-only, rate-limited: what a lender or insurer opens from the farmer's link.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/passport/v/{token}.json', [PassportController::class, 'publicJson'])->where('token', '[A-Za-z0-9]{32,128}');
    Route::get('/passport/v/{token}', [PassportController::class, 'publicShow'])->where('token', '[A-Za-z0-9]{32,128}');
    Route::post('/passport/verify', [PassportController::class, 'verify']);
});

// Krishi Bondhu — the Bangla farm assistant, and the questions it sends to district officers.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::post('/assistant/ask', [AssistantController::class, 'ask'])->middleware('throttle:30,60,assistant-ask');
    Route::get('/assistant/history', [AssistantController::class, 'history']);
    Route::post('/assistant/{message}/escalate', [AssistantController::class, 'escalate'])->middleware('throttle:30,60,assistant-escalate');
    Route::get('/officer/questions', [OfficerQuestionController::class, 'index']);
    Route::post('/officer/questions/{question}/answer', [OfficerQuestionController::class, 'answer']);
});

// Outbreak Radar: disease clusters from verified scans, district risk forecast, farmer warnings.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/outbreaks', [OutbreakController::class, 'index']);
    Route::get('/outbreaks/risk', [OutbreakController::class, 'risk']);
    Route::get('/outbreaks/nearby', [OutbreakController::class, 'nearby']);
    Route::get('/outbreaks/{outbreak}', [OutbreakController::class, 'show'])->whereNumber('outbreak');
});

// Disaster Shield — declared disasters, 2-tap damage reports, officer verification, relief exports.
Route::middleware(['auth:sanctum', RefreshTokenExpiry::class])->group(function () {
    Route::get('/disasters', [DisasterController::class, 'index']);
    Route::post('/disasters', [DisasterController::class, 'store']);
    Route::get('/disasters/{disaster}', [DisasterController::class, 'show'])->whereNumber('disaster');
    Route::post('/disasters/{disaster}/activate', [DisasterController::class, 'activate'])->whereNumber('disaster');
    Route::post('/disasters/{disaster}/close', [DisasterController::class, 'close'])->whereNumber('disaster');
    Route::get('/disasters/{disaster}/summary', [DisasterController::class, 'summary'])->whereNumber('disaster');
    Route::get('/disasters/{disaster}/export.csv', [DisasterController::class, 'exportCsv'])->whereNumber('disaster');
    Route::get('/disasters/{disaster}/report', [DisasterController::class, 'report'])->whereNumber('disaster');
    Route::post('/disasters/{disaster}/reports', [DamageReportController::class, 'store'])->whereNumber('disaster')->middleware('throttle:20,1');
    Route::get('/damage-reports', [DamageReportController::class, 'index']);
    Route::post('/damage-reports/{report}/verify', [DamageReportController::class, 'verify'])->whereNumber('report');
    Route::get('/damage-reports/{report}/photos/{index}', [DamageReportController::class, 'photo'])->whereNumber(['report', 'index']);
    Route::get('/damage-reports/{report}/voice', [DamageReportController::class, 'voice'])->whereNumber('report');
});
