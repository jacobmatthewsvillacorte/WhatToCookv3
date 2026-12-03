<?php

use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\AdminRecipeController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('admin.login');
});

Route::get('/login', function () {
    return redirect()->route('admin.login');
})->name('login');

Route::middleware('guest')->group(function () {
    Route::get('/admin/login', [AdminAuthController::class, 'create'])->name('admin.login');
    Route::post('/admin/login', [AdminAuthController::class, 'store'])->middleware('throttle:auth')->name('admin.login.store');
});

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::redirect('/', '/admin/recipes')->name('home');
    Route::get('/nutrition/search', [AdminRecipeController::class, 'nutritionSearch'])->name('nutrition.search');
    Route::get('/meal-plans', [AdminRecipeController::class, 'mealPlansIndex'])->name('meal-plans.index');
    Route::resource('recipes', AdminRecipeController::class)->except('show');
    Route::post('/logout', [AdminAuthController::class, 'destroy'])->name('logout');
});
