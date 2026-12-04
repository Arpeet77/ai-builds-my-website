<?php

use App\Http\Controllers\ProjectController as C;
use Illuminate\Support\Facades\Route;

Route::get('/', [C::class, 'index'])->name('projects.index');
Route::post('/projects', [C::class, 'store'])->name('projects.store');
Route::get('/projects/{project}', [C::class, 'show'])->name('projects.show');
Route::post('/projects/{project}/rerun', [C::class, 'rerun'])->name('projects.rerun');
Route::post('/projects/{project}/questions/{question}', [C::class, 'answer'])->name('projects.answer');
Route::post('/projects/{project}/facts/{fact}/drop', [C::class, 'dropFact'])->name('projects.dropFact');
Route::post('/projects/{project}/generate', [C::class, 'generate'])->name('projects.generate');
Route::post('/projects/{project}/sections/{key}', [C::class, 'saveSection'])->name('projects.saveSection');
Route::post('/projects/{project}/sections/{key}/regenerate', [C::class, 'regenSection'])->name('projects.regenSection');
Route::post('/projects/{project}/publish', [C::class, 'publish'])->name('projects.publish');
Route::post('/projects/{project}/unpublish', [C::class, 'unpublish'])->name('projects.unpublish');
Route::get('/projects/{project}/preview', [C::class, 'preview'])->name('projects.preview');
Route::get('/projects/{project}/photo/{source}', [C::class, 'photo'])->name('projects.photo');
Route::get('/s/{slug}', [C::class, 'publicSite'])->name('site.public');
