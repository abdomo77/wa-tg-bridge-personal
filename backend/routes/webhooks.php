<?php

use App\Http\Controllers\Webhooks\TelegramWebhookController;
use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

// Provider webhooks: stateless (no session / cookies / CSRF); authenticated by signature or secret token.
Route::get('whatsapp', [WhatsAppWebhookController::class, 'verify']);
Route::post('whatsapp', [WhatsAppWebhookController::class, 'receive'])->middleware('meta.signature');
Route::post('baileys', [WhatsAppWebhookController::class, 'receive'])->middleware('baileys.signature');
Route::post('telegram', [TelegramWebhookController::class, 'receive']);
Route::post('telegram-user', [TelegramWebhookController::class, 'receiveFromAccount'])->middleware('baileys.signature:telegram');
Route::post('slack', [\App\Http\Controllers\Webhooks\SlackWebhookController::class, 'receive']);
