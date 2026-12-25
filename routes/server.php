<?php

use Illuminate\Support\Facades\Route;
use Templates\ServerController as Here;

// /api/client/servers/{server}/extensions/templates. The panel lets every person of a server through: each action checks its own rights.
Route::get('/', [Here::class, 'page']);
Route::get('/now', [Here::class, 'now']);
Route::post('/look', [Here::class, 'look']);
Route::get('/look/{job}', [Here::class, 'draft'])->whereNumber('job');
Route::post('/make', [Here::class, 'make']);
Route::post('/check', [Here::class, 'check']);
Route::post('/put', [Here::class, 'put']);
Route::post('/back', [Here::class, 'back']);
Route::post('/cancel', [Here::class, 'cancel']);
