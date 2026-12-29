<?php

declare(strict_types=1);

use App\Enums\ApiPartnerAbility;
use App\Http\Controllers\Api\FarmaChatController;
use App\Http\Controllers\CrmHandoffDeliveryController;
use App\Http\Controllers\CrmHandoffMediaController;
use App\Http\Controllers\CrmHandoffMessageController;
use App\Http\Controllers\CrmHandoffWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Puerta del CRM. Sin el grupo `web`: no abre sesión ni pide CSRF.
| La firma HMAC reemplaza a la cookie. El trabajo pesado va a Redis.
*/
Route::post('/api/crm/handoff', CrmHandoffWebhookController::class)
    ->name('crm.handoff.store');

Route::post('/api/crm/handoff/message', CrmHandoffMessageController::class)
    ->name('crm.handoff.message');

Route::post('/api/crm/handoff/status', CrmHandoffDeliveryController::class)
    ->name('crm.handoff.status');

Route::post('/api/crm/handoff/media', CrmHandoffMediaController::class)
    ->name('crm.handoff.media');

/*
| FarmaChat (farmasysdoc): identificar al titular por cédula y pasar urgentes nocturnos a la guardia de MediChat.
| Mismo token, permisos, límite y bitácora que la API de aliados (`api.partner`), cada ruta con su permiso.
*/
Route::get('/api/crm/farmachat/titular/{cedula}', [FarmaChatController::class, 'titular'])
    ->where('cedula', '[0-9]{5,10}')
    ->middleware('api.partner:'.ApiPartnerAbility::FarmaChatTitularRead->value)
    ->name('crm.farmachat.titular');

Route::post('/api/crm/farmachat/urgente', [FarmaChatController::class, 'urgent'])
    ->middleware('api.partner:'.ApiPartnerAbility::FarmaChatUrgentCreate->value)
    ->name('crm.farmachat.urgent');
