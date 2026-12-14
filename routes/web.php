<?php

use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\PageController;
use App\Support\ApplicationToken;
use Illuminate\Support\Facades\Route;

Route::get('', [PageController::class, 'index'])->name('index');
Route::get('partners', [PageController::class, 'partners'])->name('partners');
Route::get('join-club', [PageController::class, 'joinClub'])->name('join-club');
Route::get('blog', [PageController::class, 'blog'])->name('blog');
Route::get('/blog/article/{slug}', [PageController::class, 'article'])->name('article.show');
Route::get('contacts', [PageController::class, 'contacts'])->name('contacts');
Route::post('application', [ApplicationController::class, 'send'])->middleware('throttle:application')->name(
    'application.send'
);
Route::get('/services/{slug}', [PageController::class, 'serviceBySlug'])->name('service_by_slug');

// Обновляем оба токена вместе, в том числе после истечения мобильной сессии.
Route::get('csrf-token', function () {
    return response()->json([
        'token' => csrf_token(),
        'application_token' => ApplicationToken::issue(),
        'delay_ms' => ApplicationToken::MIN_DELAY_MS,
    ])->header('Cache-Control', 'private, no-store');
})->middleware('throttle:30,1')->name('csrf.token');

Route::fallback(function () {
    return view('404');
});
