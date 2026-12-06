<?php
use App\Http\Controllers\PlatformController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PlatformController::class, 'home'])->name('home');
Route::get('/login', [PlatformController::class, 'loginPage'])->name('login.page');
Route::get('/register', [PlatformController::class, 'registerPage'])->name('register.page');
Route::get('/api/events', [PlatformController::class, 'events']);
Route::get('/api/campaigns', [PlatformController::class, 'campaigns']);
Route::post('/login', [PlatformController::class, 'login'])->name('login');
Route::post('/register', [PlatformController::class, 'register'])->name('register');
Route::post('/logout', [PlatformController::class, 'logout'])->middleware('auth');
Route::get('/dashboard', [PlatformController::class, 'dashboard'])->middleware('auth');
Route::post('/api/ticket-categories/{category}/purchase', [PlatformController::class, 'purchase'])->middleware('auth');
Route::post('/api/events/{event}/scan', [PlatformController::class, 'scan'])->middleware('auth');
Route::post('/api/campaigns/{campaign}/contribute', [PlatformController::class, 'contribute'])->middleware('auth');
