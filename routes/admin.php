<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\Api\Admin\RequireSessionAuthentication;
use Templates\AdminController as Admin;

// /api/admin/extensions/templates: administrators. What makes servers or changes where files lie needs the person at the panel, not a key for programs.
Route::get('/', [Admin::class, 'all']);
Route::get('/options', [Admin::class, 'options']);
Route::get('/new', [Admin::class, 'choices']);
Route::get('/people', [Admin::class, 'people']);
Route::get('/jobs', [Admin::class, 'jobs']);
Route::middleware(RequireSessionAuthentication::class)->whereNumber(['template', 'job'])->group(function (): void {
    Route::put('/options', [Admin::class, 'save']);
    Route::post('/test', [Admin::class, 'test']);
    Route::put('/{template}', [Admin::class, 'change']);
    Route::post('/{template}/picture', [Admin::class, 'picture']);
    Route::delete('/{template}/picture', [Admin::class, 'unpicture']);
    Route::post('/new/check', [Admin::class, 'check']);
    Route::post('/new', [Admin::class, 'create']);
    Route::post('/jobs/{job}/again', [Admin::class, 'again']);
    Route::delete('/jobs/{job}', [Admin::class, 'dismiss']);
});
