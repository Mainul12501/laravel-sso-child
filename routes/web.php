<?php

use App\Http\Controllers\SsoLoginController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});



Route::get('/login', [SsoLoginController::class, 'redirectToParent'])->name('login');
Route::get('/sso/callback', [SsoLoginController::class, 'handleCallback']);
Route::post('/logout', [SsoLoginController::class, 'logout'])->name('logout')->middleware('auth');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', function () {
        return view('dashboard');
    })->name('dashboard');
});

Route::get('/create-permission', function () {
    \Spatie\Permission\Models\Permission::create(['name' => 'dev_1']);
    \Spatie\Permission\Models\Permission::create(['name' => 'dev_2']);
//    return \Spatie\Permission\Models\Permission::all();
});
