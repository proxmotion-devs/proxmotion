<?php

use App\Http\Controllers\Settings\AppearanceController;
use App\Http\Controllers\Settings\LocaleController;
use App\Http\Controllers\Settings\NotificationController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\ThemePreviewController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

// Available to guests too, so the login page can switch language.
Route::patch('locale', [LocaleController::class, 'update'])
    ->middleware('throttle:30,1')
    ->name('locale.update');

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('theme-previews/{theme}/{version}/{digest}/preview.png', ThemePreviewController::class)
        ->where('digest', '[a-f0-9]{64}')
        ->middleware('throttle:240,1,theme-previews')
        ->name('theme.preview');
    Route::get('settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');
    Route::put('settings/appearance/theme', [AppearanceController::class, 'update'])->name('appearance.theme');
    Route::put('settings/appearance/settings', [AppearanceController::class, 'settings'])->name('appearance.settings');
});

// Behind 2FA like the admin pages: which events an administrator is mailed about.
Route::middleware(['auth', 'verified', '2fa'])->group(function () {
    Route::get('settings/notifications', [NotificationController::class, 'edit'])->name('notifications.edit');
    Route::put('settings/notifications', [NotificationController::class, 'update'])->name('notifications.update');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
