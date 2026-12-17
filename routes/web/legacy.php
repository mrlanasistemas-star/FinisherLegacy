<?php

use App\Http\Controllers\LegacyTags\ActivationController;
use App\Http\Controllers\LegacyTags\ActivationNfcController;
use App\Http\Controllers\LegacyTags\LinkInviteController;
use App\Http\Controllers\LegacyTags\MyLegacyController;
use App\Http\Controllers\LegacyTags\StoryController;
use App\Http\Controllers\LegacyTags\StoryEditorController;
use App\Http\Controllers\LegacyTags\StoryPrintController;
use App\Http\Controllers\LegacyTags\StoryShareController;
use App\Http\Controllers\LegacyTags\TagOpenController;
use App\Http\Middleware\EnsureContentPinUnlocked;
use App\Http\Middleware\ShareAppDownloadBanner;
use App\Support\LegacyTags\TagCode;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Activación + Mi Legacy (docs/architecture/commerce-os.md §Activación y Mi Legacy)
|--------------------------------------------------------------------------
| /t/{code} is what the NFC chip carries (old `?src=qr` links still resolve;
| the tag no longer has a printed QR). Codes are random,
| never incremental, and every public lookup is behind `tag-open`.
*/

$legacyStoryId = '[a-z0-9]{8,16}';

Route::get('t/{code}', TagOpenController::class)
    ->where('code', TagCode::PATTERN)
    ->middleware(['throttle:tag-open', ShareAppDownloadBanner::class])
    ->name('tag.open');

// The app read a bound Tarjeta de ánimo (GET /api/v1/tags/{code} → animo_url):
// a short-lived signed hop that marks the card (nfc_card channel) and lands
// on /animo/{token} without counting a second tap.
Route::get('t/{code}/animo', [TagOpenController::class, 'cheer'])
    ->where('code', TagCode::PATTERN)
    ->middleware(['signed', 'throttle:tag-open'])
    ->name('tag.cheer');

// Web NFC (Android Chrome): write a blank chip with the same actions as the
// app API (docs/renovacion/manual-activacion-nfc.md). Before activar/{code}.
Route::middleware(['auth', 'verified'])->prefix('activar/nfc')->name('activate.nfc.')->group(function () {
    Route::get('/', [ActivationNfcController::class, 'show'])->name('show');
    Route::post('start', [ActivationNfcController::class, 'start'])->middleware('throttle:api-claim')->name('start');
    Route::post('{intent}/confirm', [ActivationNfcController::class, 'confirm'])->whereUuid('intent')->middleware('throttle:api-claim')->name('confirm');
    Route::post('{intent}/fail', [ActivationNfcController::class, 'fail'])->whereUuid('intent')->middleware('throttle:api-claim')->name('fail');
});

Route::get('activar', [ActivationController::class, 'index'])->middleware(ShareAppDownloadBanner::class)->name('activate.index');
Route::post('activar', [ActivationController::class, 'lookup'])
    ->middleware('throttle:tag-open')
    ->name('activate.lookup');

Route::middleware('throttle:tag-open')->group(function () {
    Route::get('activar/{code}', [ActivationController::class, 'show'])
        ->where('code', TagCode::PATTERN)
        ->middleware(ShareAppDownloadBanner::class)
        ->name('activate.show');
    Route::get('activar/{code}/continuar/{provider}', [ActivationController::class, 'continueTo'])
        ->where('code', TagCode::PATTERN)
        ->whereIn('provider', ['login', 'register'])
        ->name('activate.continue');
});

Route::middleware('auth')->group(function () {
    Route::post('activar/{code}', [ActivationController::class, 'store'])
        ->where('code', TagCode::PATTERN)
        ->middleware('throttle:api-claim')
        ->name('activate.store');
    Route::post('activar/{code}/recuerdo', [ActivationController::class, 'complete'])
        ->where('code', TagCode::PATTERN)
        ->name('activate.complete');
});

// "Encadena tu tarjeta a mi medalla" — invite landing (docs/NFC.md §Tarjetas encadenadas).
Route::middleware('throttle:tag-open')->prefix('encadenar/{token}')->where(['token' => '[A-Za-z0-9]{40}'])->name('link-invite.')->group(function () {
    Route::get('/', [LinkInviteController::class, 'show'])->middleware(ShareAppDownloadBanner::class)->name('show');
    Route::get('continuar/{provider}', [LinkInviteController::class, 'continueTo'])->whereIn('provider', ['login', 'register'])->name('continue');
    Route::post('/', [LinkInviteController::class, 'lookup'])->middleware('auth')->name('lookup');
});

// Recipient link ("Para mamá") — no account, no app. 40-char token.
Route::get('legacy/para/{token}', [StoryController::class, 'share'])
    ->where('token', '[A-Za-z0-9]{32,64}')
    ->middleware(['throttle:tag-open', ShareAppDownloadBanner::class])
    ->name('legacy.share.show');

Route::get('legacy/{story}', [StoryController::class, 'show'])
    ->where('story', $legacyStoryId)
    ->middleware(['throttle:tag-open', EnsureContentPinUnlocked::class, ShareAppDownloadBanner::class])
    ->name('legacy.story.show');

Route::middleware('auth')->group(function () use ($legacyStoryId) {
    Route::get('mi-legacy', MyLegacyController::class)->name('my-legacy.index');

    // EnsureContentPinUnlocked: a PIN-protected memory needs the owner's unlock.
    Route::prefix('mi-legacy/{story}')->where(['story' => $legacyStoryId])->middleware(EnsureContentPinUnlocked::class)->name('my-legacy.')->group(function () {
        Route::get('editar', [StoryEditorController::class, 'edit'])->name('edit');
        Route::patch('/', [StoryEditorController::class, 'update'])->name('update');

        Route::post('media', [StoryEditorController::class, 'storeMedia'])->middleware('throttle:uploads')->name('media.store');
        Route::patch('media/orden', [StoryEditorController::class, 'reorderMedia'])->name('media.reorder');
        Route::post('media/importar', [StoryEditorController::class, 'importMedia'])->middleware('throttle:30,1')->name('media.import');
        Route::get('fotos-compradas', [StoryEditorController::class, 'purchasedPhotos'])->name('purchased-photos');
        Route::patch('media/{media}', [StoryEditorController::class, 'updateMedia'])->whereNumber('media')->name('media.update');
        Route::delete('media/{media}', [StoryEditorController::class, 'destroyMedia'])->whereNumber('media')->name('media.destroy');

        Route::post('enlaces', [StoryShareController::class, 'store'])->middleware('throttle:30,1')->name('shares.store');
        Route::delete('enlaces/{share}', [StoryShareController::class, 'destroy'])->whereNumber('share')->name('shares.destroy');

        // Tarjetas encadenadas: invite someone to chain their own card here.
        Route::post('encadenar', [LinkInviteController::class, 'store'])->middleware('throttle:30,1')->name('link-invites.store');
        Route::delete('encadenar/{invite}', [LinkInviteController::class, 'destroy'])->whereUuid('invite')->name('link-invites.destroy');

        Route::get('imprimir', [StoryPrintController::class, 'show'])->name('print');
        Route::post('imprimir', [StoryPrintController::class, 'download'])->middleware('throttle:20,1')->name('print.download');

        Route::get('portarretrato', [StoryPrintController::class, 'portrait'])->name('portrait');
        Route::post('portarretrato', [StoryPrintController::class, 'downloadPortrait'])->middleware('throttle:20,1')->name('portrait.download');
        Route::post('portarretrato/vista-previa', [StoryPrintController::class, 'previewPortrait'])->middleware('throttle:120,1')->name('portrait.preview');
        // Saved personalizations + "Pedir este portarretrato" (docs/renovacion/portarretrato.md §Personalización).
        Route::post('portarretrato/disenos', [StoryPrintController::class, 'storeDesign'])->middleware('throttle:30,1')->name('portrait.designs.store');
        Route::patch('portarretrato/disenos/{design}', [StoryPrintController::class, 'updateDesign'])->middleware('throttle:60,1')->name('portrait.designs.update');
        Route::delete('portarretrato/disenos/{design}', [StoryPrintController::class, 'destroyDesign'])->name('portrait.designs.destroy');
        Route::post('portarretrato/disenos/{design}/pedir', [StoryPrintController::class, 'orderDesign'])->middleware('throttle:20,1')->name('portrait.designs.order');
        Route::get('descargar', [StoryEditorController::class, 'archive'])->middleware('throttle:10,1')->name('archive');
    });
});
