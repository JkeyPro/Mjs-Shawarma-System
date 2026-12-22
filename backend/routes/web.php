<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$spa = static fn (Request $request) => $request->is('api/*')
    ? abort(404)
    : response()->file(public_path('index.html'));

Route::get('/', $spa);
Route::get('/{path}', $spa)->where('path', '.*');
