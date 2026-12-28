<?php

use App\Http\Controllers\FileController;
use App\Http\Controllers\TusController;
use Illuminate\Support\Facades\Route;

Route::get('files', [FileController::class, 'index']);
Route::get('uploads/{id}', [FileController::class, 'show']);
Route::get('uploads/{id}/content', [FileController::class, 'content']);

// After the GET route, which would answer HEAD too. The server in App\Server hands these to the protocol directly.
Route::match(['OPTIONS', 'POST'], 'uploads', TusController::class);
Route::match(['OPTIONS', 'HEAD', 'PATCH', 'DELETE'], 'uploads/{id}', TusController::class);
