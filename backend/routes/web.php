<?php

use App\Http\Controllers\LoginController;
use Illuminate\Support\Facades\Route;

// The login form itself, posted by the browser rather than by JavaScript, so that
// password managers see a login happen.
Route::post('/login', [LoginController::class, 'store'])->name('login.form');
// The owners' portal's login, posted the same way and for the same reason — a
// password manager notices only a form the browser itself submitted. It signs
// in on the 'portal' guard and lands on the portal, not on the app.
Route::post('/portal-login', [LoginController::class, 'portal'])->name('portal.login.form');
// The token that post carries: the XSRF-TOKEN cookie is encrypted, so the page cannot
// read a plain one out of it, and a hidden field has nowhere to put a header.
Route::get('/csrf-token', [LoginController::class, 'token']);

Route::get('/', function () {
    return view('welcome');
});
