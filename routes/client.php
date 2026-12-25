<?php

use Illuminate\Support\Facades\Route;
use Templates\PeopleController as People;

// /api/client/extensions/templates: everybody who is signed in, for their own templates and those that are shared with them.
Route::get('/', [People::class, 'all']);
Route::post('/bring', [People::class, 'bring']);
Route::whereNumber(['template', 'version', 'person', 'job'])->group(function (): void {
    Route::put('/bring/{job}/bytes', [People::class, 'bytes']);
    Route::post('/bring/{job}/read', [People::class, 'read']);
    Route::get('/bring/{job}', [People::class, 'brought']);
    Route::post('/bring/{job}', [People::class, 'accept']);
    Route::delete('/bring/{job}', [People::class, 'refuse']);
    Route::get('/{template}', [People::class, 'one']);
    Route::put('/{template}', [People::class, 'change']);
    Route::delete('/{template}', [People::class, 'delete']);
    Route::get('/{template}/people', [People::class, 'people']);
    Route::post('/{template}/people', [People::class, 'share']);
    Route::delete('/{template}/people/{person}', [People::class, 'unshare']);
    Route::get('/{template}/versions/{version}/files', [People::class, 'files']);
    Route::get('/{template}/versions/{version}/export', [People::class, 'export']);
    Route::delete('/{template}/versions/{version}', [People::class, 'deleteVersion']);
});
