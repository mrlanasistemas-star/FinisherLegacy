<?php

use App\Http\Controllers\Api\V1\LegacyLinkController;
use App\Http\Controllers\Api\V1\LegacyTagActivationController;
use App\Http\Controllers\Api\V1\LegacyTagController;
use App\Support\LegacyTags\TagCode;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| /api/v1 Finisher Legacy Tag + stories (docs/api/v1.md §Finisher Legacy Tag)
|--------------------------------------------------------------------------
| Additive. Public tag resolve (optional Bearer personalises owned_by_me),
| authenticated activation, the athlete's stories and a policy-checked
| story read.
*/
Route::prefix('v1')->name('api.v1.')->group(function () {
    // NFC self-activation of a blank chip (docs/api/v1.md §Activación NFC). Before
    // tags/{code} so "activation" is never read as a tag code.
    Route::middleware(['auth:sanctum', 'user.token', 'throttle:api-claim'])
        ->prefix('tags/activation')
        ->name('tags.activation.')
        ->group(function () {
            Route::post('start', [LegacyTagActivationController::class, 'start'])->name('start');
            Route::post('{intent}/confirm', [LegacyTagActivationController::class, 'confirm'])->whereUuid('intent')->name('confirm');
            Route::post('{intent}/fail', [LegacyTagActivationController::class, 'fail'])->whereUuid('intent')->name('fail');
        });

    Route::get('tags/{code}', [LegacyTagController::class, 'show'])
        ->where('code', TagCode::PATTERN)
        ->middleware('throttle:tag-open')
        ->name('tags.show');

    Route::post('tags/{code}/activate', [LegacyTagController::class, 'activate'])
        ->where('code', TagCode::PATTERN)
        ->middleware(['auth:sanctum', 'user.token', 'throttle:api-claim'])
        ->name('tags.activate');

    Route::get('me/stories', [LegacyTagController::class, 'myStories'])
        ->middleware(['auth:sanctum', 'user.token'])
        ->name('me.stories.index');

    // Varias tarjetas para la misma medalla (docs/api/v1.md §Tarjetas encadenadas).
    Route::middleware(['auth:sanctum', 'user.token'])->group(function () {
        Route::get('me/linkable-stories', [LegacyLinkController::class, 'linkableStories'])->name('me.linkable-stories');

        Route::prefix('stories/{publicId}')->where(['publicId' => '[a-z0-9]{8,16}'])->name('stories.')->group(function () {
            Route::get('linked-tags', [LegacyLinkController::class, 'linkedTags'])->name('linked-tags.index');
            Route::get('link-invites', [LegacyLinkController::class, 'invites'])->name('link-invites.index');
            Route::post('link-invites', [LegacyLinkController::class, 'storeInvite'])->middleware('throttle:30,1')->name('link-invites.store');
        });

        Route::delete('link-invites/{token}', [LegacyLinkController::class, 'destroyInvite'])
            ->where('token', '[A-Za-z0-9]{40}')
            ->name('link-invites.destroy');
    });

    Route::get('link-invites/{token}', [LegacyLinkController::class, 'preview'])
        ->where('token', '[A-Za-z0-9]{40}')
        ->middleware('throttle:tag-open')
        ->name('link-invites.show');

    Route::get('stories/{publicId}', [LegacyTagController::class, 'story'])
        ->where('publicId', '[a-z0-9]{8,16}')
        ->middleware('throttle:tag-open')
        ->name('stories.show');
});
