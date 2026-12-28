<?php

use App\Demo\DemoController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('health', function () {
    DB::select('SELECT 1 FROM uploads LIMIT 1');

    return ['status' => 'ok'];
});
Route::view('/', 'demo');
if (config('uploads.demo')) {
    Route::post('demo/kill', [DemoController::class, 'kill']);
    Route::get('demo/killed', [DemoController::class, 'killed']);
}
