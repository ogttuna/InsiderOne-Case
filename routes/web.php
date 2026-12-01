<?php

use Illuminate\Support\Facades\Route;

// The Vue SPA owns every page URL; Laravel only serves its HTML shell.
// `api/*` (JSON API) and `up` (health check) are excluded so they never fall through to the SPA.
Route::view('/{path?}', 'app')
    ->where('path', '(?!api(?:/|$)|up$).*')
    ->name('spa');
