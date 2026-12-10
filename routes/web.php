<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BuilderSitemapController;

Route::get('/sitemap-builders.xml', BuilderSitemapController::class)->name('sitemap.builders');

Route::get('/', function () {
    return view('welcome');
});
