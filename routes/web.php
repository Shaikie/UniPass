<?php
use Illuminate\Support\Facades\Route;
Route::get('/', fn () => \Inertia\Inertia::render('Welcome', ['tagline' => __('messages.tagline')]));
