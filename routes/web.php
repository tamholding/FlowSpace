<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;


//////////////////////////////////////////////////////s//////////////////////////////////
// When the built React app is copied into public/ (single-domain hosting, e.g. Hostinger),
// serve it for every page. Otherwise show Laravel's welcome page.
$spa = function () {
    $index = public_path('index.html');
    return is_file($index) ? response()->file($index, ['Cache-Control' => 'no-cache']) : view('welcome');
};
Route::get('/', $spa);

// Serves uploaded files (avatars, attachments) when `php artisan storage:link` hasn't been run,
// e.g. on Windows. With the link in place the web server serves them directly and this never runs.
Route::get('/storage/{path}', function (string $path) {
    $path = ltrim(str_replace('\\', '/', $path), '/');
    abort_if($path === '' || str_contains($path, '..'), 404);
    $disk = Storage::disk('public');
    abort_unless($disk->exists($path), 404);
    return response()->file($disk->path($path), ['Cache-Control' => 'public, max-age=604800']);
})->where('path', '.*');

// Any other page (e.g. /attendance/payroll) goes to the React app when it is bundled in public/.
Route::fallback(function () use ($spa) {
    abort_if(request()->is('api/*') || ! is_file(public_path('index.html')), 404);
    return $spa();
});
