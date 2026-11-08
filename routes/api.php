<?php

use App\Http\Controllers\Api\AgentBookerImportController;
use App\Http\Controllers\Api\AgentSpecificationController;
use App\Http\Controllers\Api\AgentTaskController;
use App\Http\Controllers\Api\AgentTaskerImportController;
use App\Http\Controllers\Api\BookBlockGroupController;
use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\BookConversationController;
use App\Http\Controllers\Api\BookPageController;
use App\Http\Controllers\Api\BookPageEditingController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ContractorController;
use App\Http\Controllers\Api\DarklogController;
use App\Http\Controllers\Api\EntityLinkController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventTypeController;
use App\Http\Controllers\Api\FactController;
use App\Http\Controllers\Api\FilerController;
use App\Http\Controllers\Api\LoreController;
use App\Http\Controllers\Api\PlanItemController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ScopeController;
use App\Http\Controllers\Api\TaskChecklistItemController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TaskConversationController;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware(['auth:sanctum', 'active']);

Route::prefix('agent')->middleware(['auth:sanctum', 'active', 'agent', 'agent.audit'])->group(function (): void {
    Route::get('/spec', [AgentSpecificationController::class, 'show']);
    Route::get('/me', fn (Request $request): UserResource => new UserResource($request->user()));
    Route::get('/tasks', [AgentTaskController::class, 'index']);
    Route::get('/scopes', [ScopeController::class, 'index']);

    Route::prefix('/scopes/{scope}')->middleware(['scope.member', 'scope.module'])->group(function (): void {
        require __DIR__.'/content-structure.php';
        Route::prefix('specifications')->middleware(['scope.actor', 'scope.ability:specifier.view', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/specifications.php';
        });
        Route::prefix('events')->middleware(['scope.actor', 'scope.ability:task.view'])->group(function (): void {
            Route::get('/', [EventController::class, 'index']);
            Route::get('/calendar', [EventController::class, 'calendar']);
            Route::post('/', [EventController::class, 'store'])->middleware('scope.ability:task.create');
            Route::get('/{event}', [EventController::class, 'show'])->whereUlid('event');
            Route::patch('/{event}', [EventController::class, 'update'])->whereUlid('event')->middleware('scope.ability:task.update');
            Route::delete('/{event}', [EventController::class, 'destroy'])->whereUlid('event')->middleware('scope.ability:task.update');
        });
        Route::get('/event-types', [EventTypeController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::prefix('facts')->middleware(['scope.actor', 'scope.ability:fact.view', 'throttle:90,1'])->group(function (): void {
            Route::get('/options', [FactController::class, 'options']);
            Route::get('/', [FactController::class, 'index']);
            Route::post('/', [FactController::class, 'store'])->middleware('scope.ability:fact.write');
            Route::get('/{fact}', [FactController::class, 'show'])->whereUlid('fact');
            Route::patch('/{fact}', [FactController::class, 'update'])->whereUlid('fact')->middleware('scope.ability:fact.write');
            Route::delete('/{fact}', [FactController::class, 'destroy'])->whereUlid('fact')->middleware('scope.ability:fact.write');
            Route::post('/{fact}/restore', [FactController::class, 'restore'])->whereUlid('fact')->middleware('scope.ability:fact.write');
            Route::post('/{fact}/reveal', [FactController::class, 'reveal'])->whereUlid('fact')->middleware('scope.ability:fact.reveal');
        });
        Route::prefix('contacts')->middleware(['scope.actor', 'scope.ability:contact.view', 'throttle:90,1'])->group(function (): void {
            Route::get('/options', [ContactController::class, 'options']);
            Route::get('/', [ContactController::class, 'index']);
            Route::post('/', [ContactController::class, 'store'])->middleware('scope.ability:contact.write');
            Route::get('/{contact}', [ContactController::class, 'show'])->whereUlid('contact');
            Route::patch('/{contact}', [ContactController::class, 'update'])->whereUlid('contact')->middleware('scope.ability:contact.write');
            Route::delete('/{contact}', [ContactController::class, 'destroy'])->whereUlid('contact')->middleware('scope.ability:contact.write');
            Route::post('/{contact}/restore', [ContactController::class, 'restore'])->whereUlid('contact')->middleware('scope.ability:contact.write');
            Route::get('/{contact}/notes', [ContactController::class, 'notes'])->whereUlid('contact');
            Route::post('/{contact}/notes', [ContactController::class, 'storeNote'])->whereUlid('contact')->middleware('scope.ability:contact.write');
            Route::delete('/{contact}/notes/{note}', [ContactController::class, 'destroyNote'])->whereUlid(['contact', 'note'])->middleware('scope.ability:contact.write');
        });
        Route::prefix('ledger')->middleware(['scope.actor', 'scope.ability:ledger.view', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/ledger.php';
        });
        Route::prefix('exploiter')->middleware(['scope.actor', 'scope.ability:equip.view', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/exploiter.php';
        });
        Route::prefix('diagrams')->middleware(['scope.actor', 'scope.ability:task.view', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/diagrams.php';
        });
        Route::prefix('content-nodes')->middleware(['scope.actor', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/content-navigation.php';
        });
        Route::prefix('darklogs')->middleware(['scope.actor', 'scope.ability:task.view', 'throttle:90,1'])->group(function (): void {
            Route::get('/', [DarklogController::class, 'index']);
            Route::get('/options', [DarklogController::class, 'options']);
            Route::get('/candidates', [DarklogController::class, 'candidates']);
            Route::post('/', [DarklogController::class, 'store'])->middleware('scope.ability:task.create');
            Route::get('/{darklog}', [DarklogController::class, 'show'])->whereUlid('darklog');
            Route::patch('/{darklog}', [DarklogController::class, 'update'])->whereUlid('darklog')->middleware('scope.ability:task.update');
            Route::delete('/{darklog}', [DarklogController::class, 'destroy'])->whereUlid('darklog')->middleware('scope.ability:task.delete');
            Route::post('/{darklog}/links', [DarklogController::class, 'storeLink'])->whereUlid('darklog')->middleware('scope.ability:task.update');
            Route::delete('/{darklog}/links/{link}', [DarklogController::class, 'destroyLink'])->whereUlid(['darklog', 'link'])->middleware('scope.ability:task.update');
            Route::post('/{darklog}/comments', [DarklogController::class, 'storeComment'])->whereUlid('darklog')->middleware('scope.ability:task.update');
            Route::delete('/{darklog}/comments/{comment}', [DarklogController::class, 'destroyComment'])->whereUlid(['darklog', 'comment'])->middleware('scope.ability:task.update');
            Route::post('/{darklog}/kpi', [DarklogController::class, 'storeKpi'])->whereUlid('darklog')->middleware('scope.ability:task.update');
            Route::delete('/{darklog}/kpi/{allocation}', [DarklogController::class, 'destroyKpi'])->whereUlid(['darklog', 'allocation'])->middleware('scope.ability:task.update');
        });
        Route::prefix('files')->middleware(['throttle:60,1', 'scope.ability:task.view'])->group(function (): void {
            Route::get('/', [FilerController::class, 'index']);
            Route::get('/targets', [FilerController::class, 'targets'])->middleware('scope.ability:task.update');
            Route::post('/', [FilerController::class, 'store'])->middleware('scope.ability:task.update');
            Route::patch('/{file}', [FilerController::class, 'update'])->whereUlid('file')->middleware('scope.ability:task.update');
            Route::get('/{file}/preview', [FilerController::class, 'preview'])->whereUlid('file');
            Route::post('/{file}/preview', [FilerController::class, 'preparePreview'])->whereUlid('file');
            Route::get('/{file}/preview/content', [FilerController::class, 'previewContent'])->whereUlid('file');
            Route::get('/{file}/download', [FilerController::class, 'download'])->whereUlid('file');
            Route::get('/{file}/image', [FilerController::class, 'image'])->whereUlid('file');
            Route::post('/{file}/feature', [FilerController::class, 'feature'])->whereUlid('file')->middleware('scope.ability:task.update');
            Route::post('/{file}/attachments', [FilerController::class, 'attach'])->whereUlid('file')->middleware('scope.ability:task.update');
            Route::delete('/{file}', [FilerController::class, 'destroy'])->whereUlid('file')->middleware(['scope.ability:task.update', 'scope.ability:task.delete']);
        });
        Route::prefix('plans')->middleware(['throttle:60,1', 'scope.ability:report.view', 'scope.ability:task.view'])->group(function (): void {
            Route::get('/', [PlanItemController::class, 'index']);
            Route::get('/options', [PlanItemController::class, 'options']);
            Route::get('/candidates', [PlanItemController::class, 'candidates']);
            Route::get('/{planItem}', [PlanItemController::class, 'show'])->whereUlid('planItem');
            Route::post('/', [PlanItemController::class, 'store'])->middleware(['scope.ability:report.write', 'scope.ability:task.update']);
            Route::patch('/{planItem}', [PlanItemController::class, 'update'])->whereUlid('planItem')->middleware(['scope.ability:report.write', 'scope.ability:task.update']);
            Route::delete('/{planItem}', [PlanItemController::class, 'destroy'])->whereUlid('planItem')->middleware(['scope.ability:report.write', 'scope.ability:task.update']);
        });
        Route::get('/contractors/assignable', [ContractorController::class, 'assignable'])->middleware('scope.ability:task.view');
        Route::get('/projects', [ProjectController::class, 'index'])->middleware('scope.ability:task.view');
        Route::post('/projects', [ProjectController::class, 'store'])->middleware('scope.ability:task.create');
        Route::patch('/projects/reorder', [ProjectController::class, 'reorder'])->middleware('scope.ability:task.update');
        Route::get('/projects/{project}', [ProjectController::class, 'show'])->middleware('scope.ability:task.view');
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->middleware('scope.ability:task.update');
        Route::get('/lore/context', [LoreController::class, 'context'])->middleware('scope.ability:task.view');
        Route::get('/lore/areas', [LoreController::class, 'areas'])->middleware('scope.ability:task.view');
        Route::get('/lore/tags', [LoreController::class, 'tags'])->middleware('scope.ability:task.view');
        Route::get('/lore', [LoreController::class, 'index'])->middleware('scope.ability:task.view');
        Route::post('/lore', [LoreController::class, 'store'])->middleware('scope.ability:task.update');
        Route::get('/lore/{loreEntry}', [LoreController::class, 'show'])->middleware('scope.ability:task.view');
        Route::patch('/lore/{loreEntry}', [LoreController::class, 'update'])->middleware('scope.ability:task.update');
        Route::delete('/lore/{loreEntry}', [LoreController::class, 'destroy'])->middleware('scope.ability:task.delete');
        Route::post('/lore/{loreEntry}/revisions', [LoreController::class, 'revise'])->middleware('scope.ability:task.update');
        Route::patch('/lore/{loreEntry}/revisions/{loreRevision}', [LoreController::class, 'updateRevision'])->middleware('scope.ability:task.update');
        Route::get('/links', [EntityLinkController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/links/candidates', [EntityLinkController::class, 'candidates'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::delete('/links/{link}', [EntityLinkController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::post('/links', [EntityLinkController::class, 'store'])->middleware('scope.ability:task.update');
        Route::post('/imports/tasker', [AgentTaskerImportController::class, 'store'])->middleware(['scope.ability:task.create', 'scope.ability:task.update']);
        Route::post('/imports/booker', [AgentBookerImportController::class, 'store'])->middleware(['scope.ability:book.create', 'scope.ability:book.update']);
        Route::prefix('lightbooks')->middleware(['scope.actor', 'book.access:book.view', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/lightbooks.php';
        });
        Route::get('/books', [BookController::class, 'index'])->middleware('book.access:book.view');
        Route::post('/books', [BookController::class, 'store'])->middleware('book.access:book.create');
        Route::get('/books/{book}', [BookController::class, 'show'])->middleware('book.access:book.view');
        Route::patch('/books/{book}', [BookController::class, 'update'])->middleware('book.access:book.update');
        Route::delete('/books/{book}', [BookController::class, 'destroy'])->middleware('book.access:book.delete');
        Route::get('/books/{book}/pages', [BookPageController::class, 'index'])->middleware('book.access:book.view');
        Route::post('/books/{book}/pages', [BookPageController::class, 'store'])->middleware('book.access:book.update');
        Route::get('/books/{book}/pages/{bookPage}', [BookPageController::class, 'show'])->middleware('book.access:book.view');
        Route::patch('/books/{book}/pages/{bookPage}', [BookPageController::class, 'update'])->middleware('book.access:book.update');
        Route::get('/books/{book}/pages/{bookPage}/comments', [BookConversationController::class, 'comments'])->middleware('book.access:book.view');
        Route::post('/books/{book}/pages/{bookPage}/comments', [BookConversationController::class, 'storeComment'])->middleware('book.access:book.view');
        Route::delete('/books/{book}/pages/{bookPage}/comments/{comment}', [BookConversationController::class, 'destroy'])->middleware('book.access:book.view');
        Route::post('/books/{book}/pages/{bookPage}/editing', [BookPageEditingController::class, 'acquire'])->middleware('book.access:book.update');
        Route::delete('/books/{book}/pages/{bookPage}/editing', [BookPageEditingController::class, 'release'])->middleware('book.access:book.update');
        Route::post('/books/{book}/pages/{bookPage}/editing/cancel', [BookPageEditingController::class, 'cancel'])->middleware('book.access:book.update');
        Route::get('/books/{book}/pages/{bookPage}/versions', [BookPageEditingController::class, 'versions'])->middleware('book.access:book.view');
        Route::get('/books/{book}/pages/{bookPage}/versions/{version}', [BookPageEditingController::class, 'version'])->middleware('book.access:book.view');
        Route::post('/books/{book}/pages/{bookPage}/versions/{version}/restore', [BookPageEditingController::class, 'restore'])->middleware('book.access:book.update');
        Route::get('/books/{book}/pages/{bookPage}/blocks', [BookBlockGroupController::class, 'index'])->middleware('book.access:book.view');
        Route::post('/books/{book}/pages/{bookPage}/blocks', [BookBlockGroupController::class, 'store'])->middleware('book.access:book.update');
        Route::post('/books/{book}/pages/{bookPage}/blocks/reorder', [BookBlockGroupController::class, 'reorder'])->middleware('book.access:book.update');
        Route::post('/books/{book}/pages/{bookPage}/blocks/{group}/versions', [BookBlockGroupController::class, 'storeVersion'])->middleware('book.access:book.update');
        Route::delete('/books/{book}/pages/{bookPage}/blocks/{group}', [BookBlockGroupController::class, 'destroy'])->middleware('book.access:book.update');
        Route::get('/tasks', [TaskController::class, 'index'])->middleware('scope.ability:task.view');
        Route::post('/tasks', [TaskController::class, 'store'])->middleware('scope.ability:task.create');
        Route::get('/tasks/search', [TaskController::class, 'search'])->middleware('scope.ability:task.view');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->middleware('scope.ability:task.view');
        Route::patch('/tasks/{task}', [TaskController::class, 'update'])->middleware('scope.ability:task.update');
        Route::get('/tasks/{task}/checklist', [TaskChecklistItemController::class, 'index'])->middleware('scope.ability:task.view');
        Route::post('/tasks/{task}/checklist', [TaskChecklistItemController::class, 'store'])->middleware('scope.ability:task.update');
        Route::patch('/tasks/{task}/checklist/{item}', [TaskChecklistItemController::class, 'update'])->middleware('scope.ability:task.update');
        Route::get('/tasks/{task}/comments', [TaskConversationController::class, 'comments'])->middleware('scope.ability:task.view');
        Route::post('/tasks/{task}/comments', [TaskConversationController::class, 'storeComment'])->middleware('scope.ability:task.update');
        Route::delete('/tasks/{task}/comments/{comment}', [TaskConversationController::class, 'destroyComment'])->middleware('scope.ability:task.update');
        Route::patch('/tasks/{task}/comments/{comment}', [TaskConversationController::class, 'updateComment'])->middleware('scope.ability:task.update');
        Route::get('/tasks/{task}/activity', [TaskConversationController::class, 'activity'])->middleware('scope.ability:task.view');
    });
});
