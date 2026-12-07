<?php

use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\Store\CollectionController;
use Illuminate\Support\Facades\Route;

// Owned by the collections work stream (docs/architecture/commerce-os.md,
// docs/architecture/public-experience.md).

Route::get('colecciones', [CollectionController::class, 'index'])->name('collections.index');
Route::get('colecciones/{collection:slug}', [CollectionController::class, 'show'])->name('collections.show');

// Dynamic sitemap: marketing pages + published collections + active
// products + public events. Never athlete profiles or stories.
Route::get('sitemap.xml', SitemapController::class)->name('sitemap');

// Dynamic robots.txt (public/robots.txt removed so this route answers):
// production lists the private areas, every other environment disallows all.
Route::get('robots.txt', RobotsController::class)->name('robots');
