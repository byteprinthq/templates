<?php

use Illuminate\Support\Facades\Route;
use Templates\PictureController;

// /template-pictures/<picture>: the pictures of templates. The name is the check sum of the picture.
Route::get('/{id}', PictureController::class)->where('id', '[a-f0-9]{40}')->withoutMiddleware('web')->name('picture');
