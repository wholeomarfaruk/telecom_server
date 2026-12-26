<?php

use Illuminate\Support\Facades\Route;

// Second sign-in step for email / SMS one-time codes (after a correct
// password — see App\Actions\Fortify\RedirectIfTwoFactorAuthenticatable).
Route::middleware('guest')
    ->get('/two-factor-otp', \App\Livewire\Auth\OtpChallenge::class)
    ->name('two-factor.otp');

// Customer panel at the site root: customers place requests (they appear
// live on Admin → POS). Guests go to login; staff without the customer panel
// are sent to their own home (PanelMiddleware).
Route::middleware(['auth', 'panel:customer'])->group(function () {
    Route::get('/', \App\Livewire\Customer\Panel::class)->name('customer.home');
    // While staff capture a face from this tablet: its camera frames to their screen.
    Route::post('/face/frame', [\App\Http\Controllers\FaceLiveController::class, 'frame'])->middleware('throttle:400,1')->name('customer.face.frame');
});
Route::redirect('/customer', '/');

// Screen size / timezone from <x-device-fingerprint-script> (once a day per browser).
Route::post('/device-signal', [\App\Http\Controllers\DeviceSignalController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('device-signal');

// An unapproved browser asks the admin for approval (EnsureDeviceApproved shows the form).
Route::post('/device-access', \App\Http\Controllers\DeviceAccessController::class)
    ->middleware('throttle:5,1')
    ->name('device-access');

// The public website is gone; old links land on the customer panel.
Route::redirect('/site', '/');
