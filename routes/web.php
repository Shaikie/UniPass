<?php
use App\Http\Controllers\PlatformController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PlatformController::class, 'home'])->name('home');
Route::get('/login', [PlatformController::class, 'loginPage'])->name('login.page');
Route::get('/register', [PlatformController::class, 'registerPage'])->name('register.page');
Route::get('/api/events', [PlatformController::class, 'events']);
Route::get('/api/campaigns', [PlatformController::class, 'campaigns']);
Route::post('/login', [PlatformController::class, 'login'])->middleware('throttle:login')->name('login');
Route::post('/register', [PlatformController::class, 'register'])->middleware('throttle:login')->name('register');
Route::post('/logout', [PlatformController::class, 'logout'])->middleware('auth');
Route::get('/dashboard', [PlatformController::class, 'dashboard'])->middleware('auth');
Route::post('/api/ticket-categories/{category}/purchase', [PlatformController::class, 'purchase'])->middleware(['auth','throttle:checkout']);
Route::post('/api/ticket-categories/{category}/reserve', [PlatformController::class, 'reserve'])->middleware(['auth','throttle:checkout']);
Route::post('/api/events/{event}/scan', [PlatformController::class, 'scan'])->middleware(['auth','throttle:scan']);
Route::post('/api/campaigns/{campaign}/contribute', [PlatformController::class, 'contribute'])->middleware(['auth','throttle:checkout']);
Route::post('/api/payments/{payment}/refund', [PlatformController::class, 'refund'])->middleware(['auth','throttle:checkout']);
Route::post('/api/expenses', [PlatformController::class, 'requestExpense'])->middleware(['auth','throttle:checkout']);
Route::post('/api/expenses/{expense}/decision', [PlatformController::class, 'approveExpense'])->middleware(['auth','throttle:checkout']);
Route::post('/api/handovers', [PlatformController::class, 'createHandover'])->middleware(['auth','throttle:checkout']);
Route::post('/api/handovers/{handover}/accept', [PlatformController::class, 'acceptHandover'])->middleware(['auth','throttle:checkout']);
Route::get('/api/notifications', [PlatformController::class, 'notifications'])->middleware('auth');
Route::post('/api/notifications/{notification}/read', [PlatformController::class, 'readNotification'])->middleware('auth');
Route::put('/api/notification-preferences', [PlatformController::class, 'notificationPreference'])->middleware(['auth','throttle:checkout']);
Route::post('/api/events/{event}/seat-holds', [PlatformController::class, 'holdSeat'])->middleware(['auth','throttle:checkout']);
