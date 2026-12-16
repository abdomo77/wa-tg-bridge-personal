<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SlackAccountController;
use App\Http\Controllers\Api\BridgeController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\SignalAccountController;
use App\Http\Controllers\Api\TelegramAccountController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->middleware('throttle:auth')->group(function () {
    Route::post('login', [AuthController::class, 'login']);
});

Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);

    Route::get('dashboard', [DashboardController::class, 'overview']);
    Route::get('whatsapp-session', [SettingsController::class, 'whatsappSession'])->middleware('cache.headers:no_store');
    Route::post('whatsapp-session/logout', [SettingsController::class, 'whatsappLogout']);

    // Onboarding & connections
    Route::post('slack/account', [SlackAccountController::class, 'store'])->middleware('throttle:verification');
    Route::delete('slack/account', [SlackAccountController::class, 'destroy']);
    Route::put('slack/client', [SlackAccountController::class, 'storeClient'])->middleware('throttle:verification');
    Route::delete('slack/client', [SlackAccountController::class, 'destroyClient']);
    Route::get('bridge', [BridgeController::class, 'state']);
    Route::post('whatsapp/verification', [BridgeController::class, 'startPhoneVerification'])->middleware('throttle:verification');
    Route::delete('whatsapp/{id}', [BridgeController::class, 'removePhone']);
    Route::get('telegram/account', [TelegramAccountController::class, 'show']);
    Route::post('telegram/account/login/{step}', [TelegramAccountController::class, 'login'])->middleware('throttle:telegram-login');
    Route::delete('telegram/account', [TelegramAccountController::class, 'destroy']);
    Route::get('signal/account', [SignalAccountController::class, 'show']);
    Route::post('signal/account/link', [SignalAccountController::class, 'link'])->middleware('throttle:telegram-login');
    Route::delete('signal/account', [SignalAccountController::class, 'destroy']);
    Route::post('telegram/bots', [BridgeController::class, 'addBot'])->middleware('throttle:verification');
    Route::get('telegram/bots/{id}', [BridgeController::class, 'showBot']);
    Route::post('telegram/bots/{id}/token', [BridgeController::class, 'verifyBotToken'])->middleware('throttle:verification');
    Route::post('telegram/bots/{id}/test', [BridgeController::class, 'testBot'])->middleware('throttle:verification');
    Route::delete('telegram/bots/{id}', [BridgeController::class, 'removeBot']);
    Route::post('bridge/activate', [BridgeController::class, 'activate']);
    Route::post('bridge/pause', [BridgeController::class, 'pause']);
    Route::post('bridge/resume', [BridgeController::class, 'resume']);
    Route::post('bridge/disconnect', [BridgeController::class, 'disconnect']);

    // Message logs
    Route::get('messages', [MessageController::class, 'index']);
    Route::get('messages/{id}', [MessageController::class, 'show']);
    Route::post('messages/{id}/retry', [MessageController::class, 'retry']);

    // Settings / privacy
    Route::put('settings', [SettingsController::class, 'update']);
    Route::put('settings/password', [SettingsController::class, 'password']);
    Route::post('settings/revoke-consent', [SettingsController::class, 'revokeConsent']);
    Route::get('settings/export', [SettingsController::class, 'export']);
    Route::delete('account', [SettingsController::class, 'destroy']);
});
