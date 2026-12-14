<?php

use Illuminate\Support\Facades\Route;

// Single-page application (Vue). Every non-API path renders the SPA shell.
Route::view('/{any?}', 'app')->where('any', '^(?!api|webhooks|broadcasting|up|build).*$');
