<?php

use App\Http\Controllers\Labeling\Ocr\OcrCollaborationController;
use App\Http\Controllers\Labeling\Ocr\OcrExportController;
use App\Http\Controllers\Labeling\Ocr\OcrFormController;
use App\Http\Controllers\Labeling\Ocr\OcrHistoryController;
use App\Http\Controllers\Labeling\Ocr\OcrMarkController;
use App\Http\Controllers\Labeling\Ocr\OcrModelController;
use App\Http\Controllers\Labeling\Ocr\OcrPageImageController;
use App\Http\Controllers\Labeling\Ocr\OcrTemplateController;
use App\Http\Controllers\Labeling\Ocr\OcrTemplateLayoutController;
use App\Http\Controllers\Labeling\Ocr\OcrWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::prefix('ocr')->name('labeler.ocr.')->group(function () {
    Route::get('/', [OcrFormController::class, 'index'])->name('index');
    Route::post('/upload', [OcrFormController::class, 'upload'])->name('upload');
    Route::get('/progress', [OcrFormController::class, 'progress'])->name('progress');
    Route::post('/upload-defaults', [OcrFormController::class, 'saveUploadDefaults'])->name('upload_defaults');

    Route::get('/collab-token/{form}', [OcrCollaborationController::class, 'token'])->name('collab.token');
    Route::prefix('internal')->withoutMiddleware(['auth', 'role:admin,manager',
        \App\Http\Middleware\VerifyCsrfToken::class, \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class])->group(function () {
        Route::get('/forms/{form}/state', [OcrCollaborationController::class, 'state']);
        Route::post('/field-events', [OcrCollaborationController::class, 'commit']);
    });
    Route::get('/forms/{form}', [OcrWorkspaceController::class, 'show'])->name('forms.show');
    Route::get('/forms/{form}/data', [OcrWorkspaceController::class, 'data'])->name('forms.data');
    Route::get('/forms/{form}/history', [OcrHistoryController::class, 'index'])->name('forms.history');
    Route::post('/forms/{form}/restore', [OcrHistoryController::class, 'restore'])->name('forms.restore');
    Route::post('/forms/{form}/retry', [OcrFormController::class, 'retry'])->name('forms.retry');
    Route::delete('/forms/{form}', [OcrFormController::class, 'destroy'])->name('forms.destroy');
    Route::post('/forms/bulk-delete', [OcrFormController::class, 'bulkDestroy'])->name('forms.bulk_destroy');
    Route::delete('/jobs/{job}', [OcrFormController::class, 'destroyJob'])->name('jobs.destroy');
    Route::get('/forms/{form}/pages/{pageNo}/image', [OcrPageImageController::class, 'show'])->name('forms.pages.image');
    Route::post('/forms/{form}/fields/{field}', [OcrWorkspaceController::class, 'saveField'])->name('forms.fields.save');
    Route::post('/forms/{form}/pages/{pageNo}/approve', [OcrWorkspaceController::class, 'approvePage'])->name('forms.pages.approve');
    Route::post('/forms/{form}/pages/{pageNo}/assign', [OcrWorkspaceController::class, 'assignPage'])->name('forms.pages.assign');
    Route::post('/forms/{form}/reorder-pages', [OcrWorkspaceController::class, 'reorderPages'])->name('forms.reorder_pages');
    Route::post('/forms/{form}/reocr', [OcrWorkspaceController::class, 'reocr'])->name('forms.reocr');
    Route::post('/forms/{form}/extract-fields', [OcrWorkspaceController::class, 'extractFields'])->name('forms.extract_fields');
    Route::post('/forms/{form}/fields/{field}/apply-result/{result}', [OcrWorkspaceController::class, 'applyResult'])->name('forms.fields.apply_result');

    Route::post('/marks', [OcrMarkController::class, 'store'])->name('marks.store');
    Route::patch('/marks/{mark}/resolve', [OcrMarkController::class, 'resolve'])->name('marks.resolve');
    Route::delete('/marks/{mark}', [OcrMarkController::class, 'destroy'])->name('marks.destroy');
    Route::post('/marks/{mark}/comments', [OcrMarkController::class, 'storeComment'])->name('marks.comments.store');

    Route::get('/templates', [OcrTemplateController::class, 'index'])->name('templates.index');
    Route::get('/templates/{template}/pages/{page}/image', [OcrTemplateLayoutController::class, 'image'])->name('templates.image');
    Route::post('/templates/{template}/import-markdown', [OcrTemplateLayoutController::class, 'import'])->name('templates.markdown');
    Route::get('/templates/{template}', [OcrTemplateController::class, 'show'])->name('templates.show');
    Route::post('/export/generate', [OcrExportController::class, 'generate'])->name('export.generate');
    Route::get('/export', [OcrExportController::class, 'index'])->name('export.index');

    Route::middleware('role:admin')->group(function () {
        Route::post('/forms/{form}/save-template', [OcrWorkspaceController::class, 'saveAsTemplate'])->name('forms.save_template');
        Route::post('/templates/{template}/pages/{page}/reference', [OcrTemplateLayoutController::class, 'reference'])->name('templates.reference');
        Route::put('/templates/{template}/pages/{page}/boxes', [OcrTemplateLayoutController::class, 'save'])->name('templates.boxes');
        Route::post('/templates/sync', [OcrTemplateController::class, 'sync'])->name('templates.sync');
        Route::post('/templates/parse-docx', [OcrTemplateController::class, 'parseDocx'])->name('templates.parse_docx');
        Route::post('/templates/parse-file', [OcrTemplateController::class, 'parseDocx'])->name('templates.parse_file');
        Route::post('/templates/freeform-default', [OcrTemplateController::class, 'saveFreeformDefault'])->name('templates.freeform_default');
        Route::post('/templates', [OcrTemplateController::class, 'store'])->name('templates.store');
        Route::put('/templates/{template}', [OcrTemplateController::class, 'update'])->name('templates.update');
        Route::delete('/templates/{template}', [OcrTemplateController::class, 'destroy'])->name('templates.destroy');
        Route::get('/models', [OcrModelController::class, 'index'])->name('models.index');
        Route::get('/models/health', [OcrModelController::class, 'health'])->name('models.health');
        Route::post('/models/verify', [OcrModelController::class, 'verify'])->name('models.verify');
        Route::post('/models/toggle-online', [OcrModelController::class, 'toggleOnline'])->name('models.toggle_online');
        Route::post('/models/defaults', [OcrModelController::class, 'saveDefaults'])->name('models.defaults');
        Route::post('/models', [OcrModelController::class, 'store'])->name('models.store');
        Route::put('/models/{model}', [OcrModelController::class, 'update'])->name('models.update');
        Route::delete('/models/{model}', [OcrModelController::class, 'destroy'])->name('models.destroy');
        Route::post('/models/{model}/test', [OcrModelController::class, 'test'])->name('models.test');
    });
});
