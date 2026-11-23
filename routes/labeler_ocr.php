<?php

use App\Http\Controllers\Labeling\Ocr\OcrExportController;
use App\Http\Controllers\Labeling\Ocr\OcrFormController;
use App\Http\Controllers\Labeling\Ocr\OcrModelController;
use App\Http\Controllers\Labeling\Ocr\OcrTemplateController;
use Illuminate\Support\Facades\Route;

Route::prefix('ocr')->name('labeler.ocr.')->group(function () {
    Route::get('/', [OcrFormController::class, 'index'])->name('index');
    Route::get('/progress', [OcrFormController::class, 'progress'])->name('progress');
    Route::get('/templates', [OcrTemplateController::class, 'index'])->name('templates.index');
    Route::get('/export', [OcrExportController::class, 'index'])->name('export.index');

    Route::middleware('role:admin')->group(function () {
        Route::post('/templates/sync', [OcrTemplateController::class, 'sync'])->name('templates.sync');
        Route::get('/models', [OcrModelController::class, 'index'])->name('models.index');
    });
});
