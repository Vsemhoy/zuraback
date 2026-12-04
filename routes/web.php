<?php

use App\Http\Controllers\Api\BookBlockGroupController;
use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\BookConversationController;
use App\Http\Controllers\Api\BookPageController;
use App\Http\Controllers\Api\BookPageEditingController;
use App\Http\Controllers\Api\BookSpaceController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ContractorAvatarController;
use App\Http\Controllers\Api\ContractorController;
use App\Http\Controllers\Api\DarklogController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\EntityLinkController;
use App\Http\Controllers\Api\EquipController;
use App\Http\Controllers\Api\EquipOperationsController;
use App\Http\Controllers\Api\EquipTaskController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventConversationController;
use App\Http\Controllers\Api\EventSectionController;
use App\Http\Controllers\Api\EventTypeController;
use App\Http\Controllers\Api\FactController;
use App\Http\Controllers\Api\FilerController;
use App\Http\Controllers\Api\KpiController;
use App\Http\Controllers\Api\KpiProfileController;
use App\Http\Controllers\Api\LoreController;
use App\Http\Controllers\Api\MonitoringController;
use App\Http\Controllers\Api\MonthlyReportController;
use App\Http\Controllers\Api\PlanItemController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ScopeController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SExplorerController;
use App\Http\Controllers\Api\SpecificationController;
use App\Http\Controllers\Api\TaskBlockerController;
use App\Http\Controllers\Api\TaskChecklistItemController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TaskConversationController;
use App\Http\Controllers\Api\TaskPlannerController;
use App\Http\Controllers\Api\TaskRelationController;
use App\Http\Controllers\Auth\SessionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::prefix('api/auth')->middleware('spa.request')->group(function (): void {
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login');

    Route::middleware(['auth', 'active'])->group(function (): void {
        Route::get('/me', [SessionController::class, 'show']);
        Route::post('/logout', [SessionController::class, 'destroy']);
    });
});

Route::prefix('api')->middleware(['spa.request', 'auth', 'active'])->group(function (): void {
    Route::prefix('sexplorer')->middleware('throttle:60,1')->group(function (): void {
        Route::get('/status', [SExplorerController::class, 'status']);
        Route::get('/topics', [SExplorerController::class, 'topics']);
        Route::post('/topics/{topic}/download-link', [SExplorerController::class, 'link'])->whereNumber('topic')->middleware('throttle:10,1');
    });
    Route::get('/monitoring/storage', [MonitoringController::class, 'show'])->middleware('throttle:30,1');
    Route::get('/scopes', [ScopeController::class, 'index']);
    Route::post('/scopes', [ScopeController::class, 'store']);

    Route::prefix('/scopes/{scope}')->middleware(['scope.member', 'scope.module'])->group(function (): void {
        require __DIR__.'/content-structure.php';
        Route::prefix('chat')->middleware('throttle:180,1')->group(function (): void {
            require __DIR__.'/chat.php';
        });
        Route::prefix('specifications')->middleware(['scope.actor', 'scope.ability:specifier.view', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/specifications.php';
            Route::get('/{specification}/export/{format}', [SpecificationController::class, 'export'])
                ->whereUlid('specification')->whereIn('format', ['docx', 'pdf'])->middleware('throttle:8,1');
            Route::get('/{specification}/versions/{version}/export/{format}', [SpecificationController::class, 'exportVersion'])
                ->whereUlid(['specification', 'version'])->whereIn('format', ['docx', 'pdf'])->middleware('throttle:8,1');
        });
        Route::patch('/modules', [ScopeController::class, 'updateModules'])->middleware('throttle:30,1');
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
        Route::prefix('equip')->middleware(['scope.actor', 'scope.ability:equip.view', 'throttle:90,1'])->group(function (): void {
            Route::get('/options', [EquipController::class, 'options']);
            Route::get('/suppliers', [EquipOperationsController::class, 'suppliers']);
            Route::post('/suppliers', [EquipOperationsController::class, 'storeSupplier']);
            Route::get('/{thing}/operations', [EquipOperationsController::class, 'show'])->whereUlid('thing');
            Route::post('/{thing}/operations', [EquipOperationsController::class, 'store'])->whereUlid('thing');
            Route::get('/{thing}/assignments', [EquipOperationsController::class, 'assignments'])->whereUlid('thing');
            Route::get('/{thing}/compositions', [EquipOperationsController::class, 'compositions'])->whereUlid('thing');
            Route::get('/', [EquipController::class, 'index']);
            Route::post('/', [EquipController::class, 'store'])->middleware('scope.ability:equip.create');
            Route::post('/types', [EquipController::class, 'storeType'])->middleware('scope.ability:equip.types');
            Route::get('/{thing}', [EquipController::class, 'show'])->whereUlid('thing');
            Route::patch('/{thing}', [EquipController::class, 'update'])->whereUlid('thing')->middleware('scope.ability:equip.update');
            Route::get('/{thing}/tasks', [EquipTaskController::class, 'index'])->whereUlid('thing');
            Route::post('/{thing}/tasks', [EquipTaskController::class, 'store'])->whereUlid('thing')->middleware('scope.ability:equip.update');
            Route::delete('/{thing}/tasks/{task}', [EquipTaskController::class, 'destroy'])->whereUlid(['thing', 'task'])->middleware('scope.ability:equip.update');
            Route::get('/{thing}/history', [EquipController::class, 'history'])->whereUlid('thing');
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
        Route::prefix('files')->middleware(['scope.actor', 'throttle:60,1'])->group(function (): void {
            Route::get('/', [FilerController::class, 'index']);
            Route::get('/targets', [FilerController::class, 'targets']);
            Route::post('/', [FilerController::class, 'store'])->name('filer.store');
            Route::get('/{file}/image', [FilerController::class, 'image'])->whereUlid('file');
            Route::post('/{file}/feature', [FilerController::class, 'feature'])->whereUlid('file');
            Route::patch('/{file}', [FilerController::class, 'update'])->whereUlid('file');
            Route::get('/{file}/preview', [FilerController::class, 'preview'])->whereUlid('file');
            Route::post('/{file}/preview', [FilerController::class, 'preparePreview'])->whereUlid('file');
            Route::get('/{file}/preview/content', [FilerController::class, 'previewContent'])->whereUlid('file');
            Route::get('/{file}/download', [FilerController::class, 'download'])->whereUlid('file');
            Route::post('/{file}/attachments', [FilerController::class, 'attach'])->whereUlid('file');
            Route::delete('/{file}', [FilerController::class, 'destroy'])->whereUlid('file');
        });
        Route::get('/', [ScopeController::class, 'show']);
        Route::patch('/appearance', [ScopeController::class, 'updateAppearance'])->middleware('throttle:30,1');
        Route::get('/search', [SearchController::class, 'index'])->middleware('scope.actor');
        Route::get('/dashboard', [DashboardController::class, 'show'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/avatars', [ContractorAvatarController::class, 'index']);
        Route::patch('/contractors/{contractor}/avatar', [ContractorAvatarController::class, 'update'])->whereUlid('contractor');
        Route::get('/contractors/options', [ContractorController::class, 'options']);
        Route::get('/contractors/assignable', [ContractorController::class, 'assignable'])->middleware('scope.ability:task.view');
        Route::get('/contractors', [ContractorController::class, 'index']);
        Route::post('/contractors', [ContractorController::class, 'store']);
        Route::get('/contractors/{contractor}', [ContractorController::class, 'show'])->whereUlid('contractor');
        Route::patch('/contractors/{contractor}', [ContractorController::class, 'update'])->whereUlid('contractor');
        Route::put('/contractors/{contractor}/access', [ContractorController::class, 'updateAccess'])->whereUlid('contractor');
        Route::post('/contractors/{contractor}/scopes', [ContractorController::class, 'addScopes'])->whereUlid('contractor')->middleware('scope.ability:contractor.manage');
        Route::post('/contractors/{contractor}/tokens', [ContractorController::class, 'storeToken'])->whereUlid('contractor');
        Route::patch('/contractors/{contractor}/tokens/{token}', [ContractorController::class, 'updateToken'])->whereUlid('contractor')->whereNumber('token');
        Route::delete('/contractors/{contractor}/tokens/{token}', [ContractorController::class, 'destroyToken'])->whereUlid('contractor');
        Route::get('/contractors/{contractor}/activity', [ContractorController::class, 'activity'])->whereUlid('contractor');
        Route::delete('/contractors/{contractor}', [ContractorController::class, 'destroy'])->whereUlid('contractor');
        Route::post('/contractors/{contractor}/act', [ContractorController::class, 'act'])->whereUlid('contractor')->middleware('scope.ability:contractor.manage');
        Route::get('/projects', [ProjectController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/projects', [ProjectController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.create']);
        Route::patch('/projects/reorder', [ProjectController::class, 'reorder'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/projects/{project}', [ProjectController::class, 'show'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:project.delete']);
        Route::get('/kpis', [KpiController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/kpis', [KpiController::class, 'store'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::get('/kpis/stats', [KpiController::class, 'stats'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/kpis/settings', [KpiController::class, 'settings'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::put('/kpis/settings', [KpiController::class, 'updateSettings'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::patch('/kpis/{kpi}', [KpiController::class, 'update'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::delete('/kpis/{kpi}', [KpiController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::prefix('reports/monthly')->middleware(['scope.actor', 'scope.ability:report.view', 'scope.ability:task.view'])->group(function (): void {
            Route::get('/', [MonthlyReportController::class, 'show']);
            Route::get('/archives', [MonthlyReportController::class, 'index']);
            Route::post('/archives', [MonthlyReportController::class, 'store'])->middleware(['scope.ability:report.write', 'throttle:10,1']);
            Route::get('/archives/{monthlyReport}/download', [MonthlyReportController::class, 'download']);
            Route::get('/candidates', [MonthlyReportController::class, 'candidates']);
            Route::post('/plans', [MonthlyReportController::class, 'savePlan'])->middleware('scope.ability:report.write');
            Route::delete('/plans/{monthlyTaskPlan}', [MonthlyReportController::class, 'deletePlan'])->middleware('scope.ability:report.write');
        });
        Route::prefix('plans')->middleware(['scope.actor', 'scope.ability:report.view', 'scope.ability:task.view'])->group(function (): void {
            Route::get('/', [PlanItemController::class, 'index']);
            Route::get('/options', [PlanItemController::class, 'options']);
            Route::get('/candidates', [PlanItemController::class, 'candidates']);
            Route::get('/{planItem}', [PlanItemController::class, 'show']);
            Route::post('/', [PlanItemController::class, 'store'])->middleware('scope.ability:report.write');
            Route::patch('/{planItem}', [PlanItemController::class, 'update'])->middleware('scope.ability:report.write');
            Route::delete('/{planItem}', [PlanItemController::class, 'destroy'])->middleware('scope.ability:report.write');
        });
        Route::get('/departments', [DepartmentController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/departments', [DepartmentController::class, 'store'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::put('/departments/{department}', [DepartmentController::class, 'update'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::post('/tasks/{task}/claim', [DepartmentController::class, 'claim'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/kpi-profiles/{user}', [KpiProfileController::class, 'show'])->middleware(['scope.actor', 'scope.ability:report.view']);
        Route::put('/kpi-profiles/{user}', [KpiProfileController::class, 'update'])->middleware(['scope.actor', 'scope.ability:contractor.manage']);
        Route::get('/tasks', [TaskController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/planner', [TaskPlannerController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/planner/tails', [TaskPlannerController::class, 'storeTail'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::patch('/planner/tails/{tail}', [TaskPlannerController::class, 'moveTail'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/planner/tails/{tail}', [TaskPlannerController::class, 'destroyTail'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::post('/planner/tasks/{task}/copy', [TaskPlannerController::class, 'copyTask'])->middleware(['scope.actor', 'scope.ability:task.create']);
        Route::patch('/planner/tasks/bulk', [TaskPlannerController::class, 'bulk'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::post('/tasks', [TaskController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.create']);
        Route::get('/tasks/search', [TaskController::class, 'search'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::delete('/tasks/trash', [TaskController::class, 'purgeTrash'])->middleware(['scope.actor', 'scope.ability:task.delete']);
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::patch('/tasks/{task}', [TaskController::class, 'update'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:task.delete']);
        Route::patch('/tasks/{task}/move', [TaskController::class, 'move'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::post('/tasks/{task}/detach', [TaskController::class, 'detach'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/tasks/{task}/checklist', [TaskChecklistItemController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/tasks/{task}/checklist', [TaskChecklistItemController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::patch('/tasks/{task}/checklist/{item}', [TaskChecklistItemController::class, 'update'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/tasks/{task}/checklist/{item}', [TaskChecklistItemController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::post('/tasks/{task}/checklist/{item}/convert-to-subtask', [TaskChecklistItemController::class, 'convertToSubtask'])->middleware(['scope.actor', 'scope.ability:task.create']);
        Route::get('/tasks/{task}/blockers', [TaskBlockerController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/tasks/{task}/blockers', [TaskBlockerController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::patch('/tasks/{task}/blockers/{blocker}/resolve', [TaskBlockerController::class, 'resolve'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/tasks/{task}/relations', [TaskRelationController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/tasks/{task}/relations', [TaskRelationController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/tasks/{task}/relations/{link}', [TaskRelationController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/tasks/{task}/comments', [TaskConversationController::class, 'comments'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/tasks/{task}/comments', [TaskConversationController::class, 'storeComment'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/tasks/{task}/comments/{comment}', [TaskConversationController::class, 'destroyComment'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::patch('/tasks/{task}/comments/{comment}', [TaskConversationController::class, 'updateComment'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/tasks/{task}/activity', [TaskConversationController::class, 'activity'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/lore/context', [LoreController::class, 'context'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/lore/areas', [LoreController::class, 'areas'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/lore/areas', [LoreController::class, 'storeArea'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/lore/tags', [LoreController::class, 'tags'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/lore', [LoreController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/lore', [LoreController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/lore/{loreEntry}', [LoreController::class, 'show'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::patch('/lore/{loreEntry}', [LoreController::class, 'update'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/lore/{loreEntry}', [LoreController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:task.delete']);
        Route::post('/lore/{loreEntry}/revisions', [LoreController::class, 'revise'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::patch('/lore/{loreEntry}/revisions/{loreRevision}', [LoreController::class, 'updateRevision'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::patch('/lore/{loreEntry}/star', [LoreController::class, 'star'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::prefix('lightbooks')->middleware(['scope.actor', 'book.access:book.view', 'throttle:90,1'])->group(function (): void {
            require __DIR__.'/lightbooks.php';
        });
        Route::get('/books', [BookController::class, 'index'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::get('/book-comments/recent', [BookConversationController::class, 'recent'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::get('/book-spaces', [BookSpaceController::class, 'index'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::post('/book-spaces', [BookSpaceController::class, 'store'])->middleware(['scope.actor', 'book.access:book.create']);
        Route::patch('/book-spaces/reorder', [BookSpaceController::class, 'reorder'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::patch('/book-spaces/{bookSpace}', [BookSpaceController::class, 'update'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::delete('/book-spaces/{bookSpace}', [BookSpaceController::class, 'destroy'])->middleware(['scope.actor', 'book.access:book.delete']);
        Route::post('/books', [BookController::class, 'store'])->middleware(['scope.actor', 'book.access:book.create']);
        Route::get('/books/{book}', [BookController::class, 'show'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::patch('/books/{book}', [BookController::class, 'update'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::patch('/books/{book}/star', [BookController::class, 'star'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::delete('/books/{book}', [BookController::class, 'destroy'])->middleware(['scope.actor', 'book.access:book.delete']);
        Route::get('/books/{book}/pages', [BookPageController::class, 'index'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::post('/books/{book}/pages', [BookPageController::class, 'store'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::get('/books/{book}/pages/{bookPage}', [BookPageController::class, 'show'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::patch('/books/{book}/pages/{bookPage}', [BookPageController::class, 'update'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::get('/books/{book}/pages/{bookPage}/comments', [BookConversationController::class, 'comments'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::post('/books/{book}/pages/{bookPage}/comments', [BookConversationController::class, 'storeComment'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::delete('/books/{book}/pages/{bookPage}/comments/{comment}', [BookConversationController::class, 'destroy'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::post('/books/{book}/pages/{bookPage}/editing', [BookPageEditingController::class, 'acquire'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::delete('/books/{book}/pages/{bookPage}/editing', [BookPageEditingController::class, 'release'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::post('/books/{book}/pages/{bookPage}/editing/cancel', [BookPageEditingController::class, 'cancel'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::get('/books/{book}/pages/{bookPage}/versions', [BookPageEditingController::class, 'versions'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::get('/books/{book}/pages/{bookPage}/versions/{version}', [BookPageEditingController::class, 'version'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::post('/books/{book}/pages/{bookPage}/versions/{version}/restore', [BookPageEditingController::class, 'restore'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::get('/books/{book}/pages/{bookPage}/blocks', [BookBlockGroupController::class, 'index'])->middleware(['scope.actor', 'book.access:book.view']);
        Route::post('/books/{book}/pages/{bookPage}/blocks', [BookBlockGroupController::class, 'store'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::post('/books/{book}/pages/{bookPage}/blocks/reorder', [BookBlockGroupController::class, 'reorder'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::post('/books/{book}/pages/{bookPage}/blocks/{group}/versions', [BookBlockGroupController::class, 'storeVersion'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::delete('/books/{book}/pages/{bookPage}/blocks/{group}', [BookBlockGroupController::class, 'destroy'])->middleware(['scope.actor', 'book.access:book.update']);
        Route::get('/event-types', [EventTypeController::class, 'index']);
        Route::post('/event-types', [EventTypeController::class, 'store']);
        Route::get('/event-sections', [EventSectionController::class, 'index']);
        Route::post('/event-sections', [EventSectionController::class, 'store']);
        Route::get('/events', [EventController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/events', [EventController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.create']);
        Route::get('/events/calendar', [EventController::class, 'calendar'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/events/{event}', [EventController::class, 'show'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::patch('/events/{event}', [EventController::class, 'update'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/events/{event}', [EventController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/events/{event}/comments', [EventConversationController::class, 'comments'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/events/{event}/comments', [EventConversationController::class, 'storeComment'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::get('/links/candidates', [EntityLinkController::class, 'candidates'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::get('/links', [EntityLinkController::class, 'index'])->middleware(['scope.actor', 'scope.ability:task.view']);
        Route::post('/links', [EntityLinkController::class, 'store'])->middleware(['scope.actor', 'scope.ability:task.update']);
        Route::delete('/links/{link}', [EntityLinkController::class, 'destroy'])->middleware(['scope.actor', 'scope.ability:task.update']);
    });
});

Route::prefix('api/contractors')->middleware(['spa.request', 'auth', 'active'])->group(function (): void {
    Route::delete('/acting', [ContractorController::class, 'stopActing']);
});
