<?php

use Illuminate\Support\Facades\Route;

// Everything that isn't /api/* is handled by the React router.
Route::view('/{any?}', 'app')->where('any', '^(?!api).*$');

