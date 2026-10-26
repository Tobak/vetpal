<?php

use App\Http\Controllers\LoginController;
use Illuminate\Support\Facades\Route;

// The login form itself, posted by the browser rather than by JavaScript, so that
// password managers see a login happen. Rate-limited like /api/login.
Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:6,1')->name('login.form');
// The token that post carries: the XSRF-TOKEN cookie is encrypted, so the page cannot
// read a plain one out of it, and a hidden field has nowhere to put a header.
Route::get('/csrf-token', [LoginController::class, 'token'])->middleware('throttle:30,1');

Route::get('/', function () {
    return view('welcome');
});
