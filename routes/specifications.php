<?php

use App\Http\Controllers\Api\SpecificationController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SpecificationController::class, 'index']);
Route::get('/options', [SpecificationController::class, 'options']);
Route::post('/', [SpecificationController::class, 'store'])->middleware('scope.ability:specifier.create');
Route::get('/{specification}', [SpecificationController::class, 'show'])->whereUlid('specification');
Route::patch('/{specification}', [SpecificationController::class, 'update'])->whereUlid('specification')->middleware('scope.ability:specifier.update');
Route::delete('/{specification}', [SpecificationController::class, 'destroy'])->whereUlid('specification')->middleware('scope.ability:specifier.delete');
Route::get('/{specification}/candidates', [SpecificationController::class, 'candidates'])->whereUlid('specification');
Route::get('/{specification}/versions/{version}', [SpecificationController::class, 'version'])->whereUlid(['specification', 'version']);
Route::post('/{specification}/approve', [SpecificationController::class, 'approve'])->whereUlid('specification')->middleware('scope.ability:specifier.approve');
Route::post('/{specification}/revise', [SpecificationController::class, 'revise'])->whereUlid('specification')->middleware('scope.ability:specifier.approve');
Route::put('/{specification}/outline', [SpecificationController::class, 'reorder'])->whereUlid('specification')->middleware('scope.ability:specifier.update');
Route::put('/{specification}/composition', [SpecificationController::class, 'replaceComposition'])->whereUlid('specification')->middleware('scope.ability:specifier.update');
Route::post('/{specification}/items', [SpecificationController::class, 'storeItem'])->whereUlid('specification')->middleware('scope.ability:specifier.update');
Route::prefix('/{specification}/items/{item}')->whereUlid(['specification', 'item'])->group(function (): void {
    Route::patch('/', [SpecificationController::class, 'updateItem'])->middleware('scope.ability:specifier.update');
    Route::delete('/', [SpecificationController::class, 'destroyItem'])->middleware('scope.ability:specifier.update');
    Route::post('/tasks', [SpecificationController::class, 'deriveTask'])->middleware('scope.ability:specifier.update');
    Route::post('/task-links', [SpecificationController::class, 'linkTask'])->middleware('scope.ability:specifier.update');
    Route::get('/comments', [SpecificationController::class, 'comments']);
    Route::post('/comments', [SpecificationController::class, 'storeComment'])->middleware('scope.ability:specifier.update');
    Route::delete('/comments/{comment}', [SpecificationController::class, 'destroyComment'])->whereUlid('comment')->middleware('scope.ability:specifier.update');
});
