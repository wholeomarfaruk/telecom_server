<?php

use App\Http\Controllers\Admin\CompanyPrintController;
use App\Http\Controllers\Admin\FileUploadController;
use Illuminate\Support\Facades\Route;

Route::get('/dashboard', \App\Livewire\Admin\Dashboard\Dashboard::class)->name('dashboard');

//user managements
Route::get('/users', App\Livewire\Admin\Users\Users::class)->name('users')->middleware('can:user.view');

// Master profiles (customers, employees, vendors, owners, …)
Route::prefix('profiles')->name('profiles.')->group(function () {
    Route::get('/', App\Livewire\Admin\Profiles\ProfileList::class)->name('index');
    Route::get('/types', App\Livewire\Admin\Profiles\ProfileTypes::class)->name('types');
    Route::get('/create', App\Livewire\Admin\Profiles\ProfileForm::class)->name('create');
    Route::get('/{profile}/edit', App\Livewire\Admin\Profiles\ProfileForm::class)->name('edit');
});

// Profile and Settings
Route::get('/profile', App\Livewire\Admin\Profile\Profile::class)->name('profile');
Route::get('/settings', App\Livewire\Admin\Settings\Settings::class)->name('settings');

//permissions
Route::get('/permissions/roles', App\Livewire\Admin\Permissions\RoleList::class)->name('roles.list');
Route::get('/permissions/role/create', App\Livewire\Admin\Permissions\RoleCreate::class)->name('roles.create');
Route::get('/permissions/role/edit/{id}', App\Livewire\Admin\Permissions\RoleCreate::class)->name('roles.edit');
Route::get('/permissions/panels', App\Livewire\Admin\Permissions\PanelList::class)->name('permissions.panels');

// Site Settings
Route::get('/site-settings', App\Livewire\Admin\SiteSettings\SiteSettings::class)->name('site-settings')->middleware('can:site_settings.manage');
Route::get('/site-settings/countries',  App\Livewire\Admin\Settings\Countries::class)->name('settings.countries')->middleware('can:site_settings.manage');
Route::get('/site-settings/genders',    App\Livewire\Admin\Settings\Genders::class)->name('settings.genders')->middleware('can:site_settings.manage');
Route::get('/site-settings/currencies', App\Livewire\Admin\Settings\Currencies::class)->name('settings.currencies')->middleware('can:site_settings.manage');
Route::get('/site-settings/languages', App\Livewire\Admin\Localization\LanguageList::class)->name('settings.languages')->middleware('can:site_settings.manage');
Route::get('/site-settings/languages/create', App\Livewire\Admin\Localization\LanguageForm::class)->name('settings.languages.create')->middleware('can:site_settings.manage');
Route::get('/site-settings/languages/{id}/edit', App\Livewire\Admin\Localization\LanguageForm::class)->name('settings.languages.edit')->middleware('can:site_settings.manage');
Route::get('/site-settings/company/print', CompanyPrintController::class)->name('company.print')->middleware('can:site_settings.manage');

// Advance
Route::get('/settings/advance/developer-tools', App\Livewire\Admin\DeveloperTools\DeveloperTools::class)->name('settings.advance.developer-tools');
Route::get('/settings/advance/system-health', App\Livewire\Admin\Advance\SystemHealth::class)->name('settings.advance.system-health');
Route::get('/settings/advance/license-configuration', App\Livewire\Admin\Advance\LicenseConfiguration::class)->name('settings.advance.license-configuration');
Route::get('/settings/advance/media', App\Livewire\Admin\Advance\MediaSettings::class)->name('settings.advance.media');
Route::get('/settings/advance/queue-setup', App\Livewire\Admin\Advance\QueueSetup::class)->name('settings.advance.queue-setup');

Route::prefix('settings/advance/sms-configuration')->name('settings.advance.sms-configuration.')->group(function () {
    Route::get('/', App\Livewire\Admin\Sms\Dashboard::class)->name('dashboard');
    Route::get('/configuration', App\Livewire\Admin\Sms\GatewayConfiguration::class)->name('configuration');
    Route::get('/templates', App\Livewire\Admin\Sms\Templates::class)->name('templates');
    Route::get('/logs', App\Livewire\Admin\Sms\MessageLogs::class)->name('logs');
    Route::get('/settings', App\Livewire\Admin\Sms\Settings::class)->name('settings');
    Route::get('/advanced', App\Livewire\Admin\Sms\Advanced::class)->name('advanced');
});

Route::prefix('settings/advance/email-configuration')->name('settings.advance.email-configuration.')->group(function () {
    Route::get('/', App\Livewire\Admin\Email\Providers::class)->name('providers');
    Route::get('/settings', App\Livewire\Admin\Email\Settings::class)->name('settings');
    Route::get('/templates', App\Livewire\Admin\Email\Templates::class)->name('templates');
    Route::get('/testing', App\Livewire\Admin\Email\Testing::class)->name('testing');
    Route::get('/logs', App\Livewire\Admin\Email\Logs::class)->name('logs');
});

Route::prefix('settings/advance/notification-configuration')->name('settings.advance.notification-configuration.')->group(function () {
    Route::get('/', App\Livewire\Admin\Notifications\Dashboard::class)->name('dashboard');
    Route::get('/channels', App\Livewire\Admin\Notifications\Channels::class)->name('channels');
    Route::get('/events', App\Livewire\Admin\Notifications\Events::class)->name('events');
    Route::get('/templates', App\Livewire\Admin\Notifications\Templates::class)->name('templates');
    Route::get('/queue', App\Livewire\Admin\Notifications\Queue::class)->name('queue');
    Route::get('/logs', App\Livewire\Admin\Notifications\Logs::class)->name('logs');
});
Route::post('/push/subscribe', App\Http\Controllers\Admin\PushSubscriptionController::class)->name('push.subscribe');

// Devices — tracked browsers, who's online, IP / device / user blocks
Route::prefix('devices')->name('devices.')->group(function () {
    Route::get('/', App\Livewire\Admin\Devices\DeviceList::class)->name('index');
    Route::get('/active', App\Livewire\Admin\Devices\ActiveNow::class)->name('active');
    Route::get('/sessions', App\Livewire\Admin\Devices\Sessions::class)->name('sessions');
    Route::get('/blocks', App\Livewire\Admin\Devices\BlockList::class)->name('blocks');
    Route::get('/access-requests', App\Livewire\Admin\Devices\AccessRequests::class)->name('access');
    Route::get('/{device}', App\Livewire\Admin\Devices\DeviceDetail::class)->whereNumber('device')->name('show');
});

// Customers: their numbers (own, family, wallets, meters) and khata
Route::prefix('customers')->name('customers.')->group(function () {
    Route::get('/', App\Livewire\Admin\Customers\CustomerList::class)->name('index');
    Route::get('/faces', App\Livewire\Admin\Customers\FaceApprovals::class)->name('faces');   // new faces from the customer panel: link to a customer
    Route::get('/faces/{face}/photo', App\Http\Controllers\Admin\CustomerFacePhotoController::class)->whereNumber('face')->name('faces.photo');
    Route::get('/faces/live/{tablet}', [App\Http\Controllers\FaceLiveController::class, 'view'])->whereNumber('tablet')->middleware('throttle:400,1')->name('faces.live');
    Route::get('/{profile}', App\Livewire\Admin\Customers\CustomerDetail::class)->name('show');
});

// Shops / branches (owner) and each shop's cash drawer
Route::get('/shops', App\Livewire\Admin\Shops\ShopList::class)->name('shops.index');
Route::get('/shops/commission', App\Livewire\Admin\Shops\Commissions::class)->name('shops.commission');
Route::get('/cash', App\Livewire\Admin\Shops\CashDrawer::class)->name('cash.index');

// Transactions: live POS (requests, cash outs, dues) and history
Route::prefix('transactions')->name('transactions.')->group(function () {
    Route::get('/pos', App\Livewire\Admin\Transactions\Pos::class)->name('pos');
    Route::get('/history', App\Livewire\Admin\Transactions\History::class)->name('history');
});

// Service agents (Android phones running USSD actions), their SIMs, and services
Route::prefix('phones')->name('agents.')->group(function () {
    Route::get('/', App\Livewire\Admin\Agents\AgentList::class)->name('index');
    Route::get('/sims', App\Livewire\Admin\Agents\SimList::class)->name('sims');
    Route::get('/sms-inbox', App\Livewire\Admin\Agents\SmsInbox::class)->name('sms-inbox');
    Route::get('/{agent}', App\Livewire\Admin\Agents\AgentDetail::class)->whereNumber('agent')->name('show');
});
Route::get('/wallets', App\Livewire\Admin\Services\ServiceList::class)->name('wallets.index');                  // bKash, Rocket … (hold balance)
Route::get('/wallets/library', App\Livewire\Admin\Services\Library::class)->name('wallets.library');   // saved USSD scripts, issue rules, SMS rules
Route::get('/wallets/{wallet}', App\Livewire\Admin\Services\WalletDetail::class)->whereNumber('wallet')->name('wallets.show');   // one wallet: accounts, ledger, actions, rules …
Route::get('/services', App\Livewire\Admin\Services\ProductList::class)->name('services.index');     // mobile recharge, DPDC … (what customers buy)
Route::get('/services/display', App\Livewire\Admin\Services\ServiceDisplay::class)->name('services.display');   // which tiles show on POS / customer panel

// Request Monitor — every request, auto-detected issues, errors, slow endpoints
Route::get('/request-monitor', App\Livewire\Admin\Monitoring\RequestMonitor::class)->name('request-monitor');

// Activity Log
Route::get('/activity-log', App\Livewire\Admin\ActivityLog\ActivityLog::class)->name('activity-log')->middleware('can:activity_log.view');

//uploads
Route::get('/uploads', App\Livewire\Admin\File\Uploads::class)->name('uploads')->middleware('can:upload.manage');
Route::post('/upload', [FileUploadController::class, 'storeAdmin']);
Route::delete('/upload/revert', [FileUploadController::class, 'revertAdmin']);
