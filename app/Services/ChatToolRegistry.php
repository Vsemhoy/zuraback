<?php

namespace App\Services;

use App\Models\ChatGroup;
use App\Models\Scope;
use App\Models\User;
use LogicException;

class ChatToolRegistry
{
    public const SOURCES = [
        'tasks' => ['label' => 'Задачи', 'module' => 'tasker', 'ability' => 'task.view'],
        'calendar' => ['label' => 'Календарь', 'module' => 'calendar', 'ability' => 'task.view'],
        'kpi' => ['label' => 'KPI', 'module' => 'kpi', 'ability' => 'report.view'],
        'departments' => ['label' => 'Отделы', 'module' => 'departments', 'ability' => 'task.view'],
        'projects' => ['label' => 'Проекты', 'module' => 'projector', 'ability' => 'task.view'],
        'books' => ['label' => 'Книги', 'module' => 'booker', 'ability' => 'book.view'],
        'lightbooks' => ['label' => 'Lightbook', 'module' => 'content', 'ability' => 'book.view'],
        'events' => ['label' => 'Ивенты', 'module' => 'eventor', 'ability' => 'task.view'],
        'ledger' => ['label' => 'Леджер', 'module' => 'ledger', 'ability' => 'ledger.view'],
        'lore' => ['label' => 'ЛОР', 'module' => 'lore', 'ability' => 'task.view'],
        'darklogs' => ['label' => 'Дарклог', 'module' => 'darklog', 'ability' => 'task.view'],
        'equip' => ['label' => 'Экипа', 'module' => 'equip', 'ability' => 'equip.view'],
        'exploiter' => ['label' => 'Эксплуатация', 'module' => 'exploiter', 'ability' => 'equip.view'],
        'files' => ['label' => 'Файлы', 'module' => null, 'ability' => 'task.view'],
        'diagrams' => ['label' => 'Диаграммы', 'module' => 'content', 'ability' => 'task.view'],
        'facts' => ['label' => 'Фактор', 'module' => 'factor', 'ability' => 'fact.view'],
        'contacts' => ['label' => 'Контакты', 'module' => 'contactor', 'ability' => 'contact.view'],
        'plans' => ['label' => 'Планы', 'module' => 'planner', 'ability' => 'report.view'],
        'reports' => ['label' => 'Отчёты', 'module' => 'reporter', 'ability' => 'report.view'],
        'specifications' => ['label' => 'Спецификации', 'module' => 'specifier', 'ability' => 'specifier.view'],
    ];

    public function __construct(private readonly ContractorAccessService $access, private readonly ChatAccessService $chatAccess) {}

    public function context(User $user, Scope $scope, ChatGroup $group): array
    {
        abort_unless($this->chatAccess->group($user, $scope, $group), 404);
        $sources = [];
        foreach (self::SOURCES as $id => $source) {
            if (($group->sources === null || in_array($id, $group->sources, true))
                && ($source['module'] === null || $scope->moduleEnabled($source['module']))
                && $this->access->allows($user, $scope, $source['ability'], $group->project)) {
                $sources[] = $id;
            }
        }

        return ['user_id' => $user->id, 'scope_id' => $scope->id, 'project_id' => $group->project_id,
            'sources' => $sources, 'read_only' => true];
    }

    public function definitions(?ChatGroup $group = null): array
    {
        return [...($group?->http_rules ? [app(ChatHttpTool::class)->definition($group->http_rules)] : []),
            ...($group?->web_enabled ? app(ChatWebTool::class)->definitions() : []),
            ...($group ? app(ChatDataTool::class)->definitions($this->context($group->user, $group->scope, $group)['sources']) : [])];
    }

    public function execute(string $name, array $arguments, array $context): never
    {
        throw new LogicException('Произвольные действия не разрешены. Используйте инструменты только для чтения.');
    }
}
