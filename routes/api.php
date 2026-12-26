<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AppAuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

/*
| Android app — see docs/android-phone-api.md
|
| Gate 1 (app.device):      the token's device is approved for the user
| Gate 2 (phone.approved):  that device is an approved service phone
*/
Route::prefix('app')->group(function () {
    Route::post('/login', [AppAuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/pair', [AppAuthController::class, 'pair'])->middleware('throttle:30,1');   // QR sign-in; the app asks every 3 s while it waits

    Route::middleware(['auth:sanctum', 'app.device'])->group(function () {
        Route::get('/me', [AppAuthController::class, 'me']);
        Route::post('/logout', [AppAuthController::class, 'logout']);
    });
});

Route::prefix('phone')->middleware(['auth:sanctum', 'app.device'])->group(function () {
    Route::post('/register', [AgentController::class, 'register'])->middleware('throttle:20,1');
    Route::get('/status', [AgentController::class, 'status']);

    Route::middleware('phone.approved')->group(function () {
        Route::post('/heartbeat', [AgentController::class, 'heartbeat']);
        Route::post('/received', [AgentController::class, 'ack']);   // HTTP fallback for app-received
        Route::post('/balance', [AgentController::class, 'balance']); // same as socket app-balance
        Route::post('/sms', [AgentController::class, 'sms']);         // same as socket app-sms
        Route::post('/proof', [AgentController::class, 'proof'])->middleware('throttle:30,1'); // a wallet app receipt shared to the app
        Route::post('/job-result', [AgentController::class, 'jobResult']); // same as socket app-job-result
        Route::post('/job-status', [AgentController::class, 'jobStatus']); // same as socket app-job-status
        Route::post('/job-start', [AgentController::class, 'jobStart']);   // asked before every dial
        Route::post('/job-input', [AgentController::class, 'jobInput']);   // same as socket app-need-input
        Route::post('/pause', [AgentController::class, 'pause']);          // { paused: true|false } — no new jobs while paused
        Route::get('/config', [AgentController::class, 'config']);
    });
});

// Pusher Channels webhooks (BROADCAST_CONNECTION=pusher): the phone's socket
// events and disconnects. Signed with the Pusher secret, no token.
Route::post('/pusher/webhook', \App\Http\Controllers\Api\PusherWebhookController::class)
    ->name('pusher.webhook');
