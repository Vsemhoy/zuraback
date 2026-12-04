<?php

namespace Database\Seeders;

use App\Models\Book;
use App\Models\BookBlock;
use App\Models\BookBlockGroup;
use App\Models\ChatGroup;
use App\Models\Diagram;
use App\Models\Event;
use App\Models\Fact;
use App\Models\LoreEntry;
use App\Models\Project;
use App\Models\Scope;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BoDemoContentSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Демо-контент БО разрешён только в local/testing.');
        }
        $user = User::where('email', 'tester@example.test')->firstOrFail();
        $scope = Scope::where('owner_id', $user->id)->where('name', 'BASE')->firstOrFail();
        DB::transaction(function () use ($user, $scope): void {
            $project = Project::firstOrCreate(['scope_id' => $scope->id, 'key' => 'BODEMO'], [
                'created_by' => $user->id, 'title' => '[ДЕМО БО] Картофельная лаборатория', 'status' => 'planning', 'visibility' => 'scope',
                'color' => '#8b79c6', 'include_in_reports' => false, 'show_in_eventor' => true,
                'description' => 'Вымышленный проект для проверки поиска и чтения БО. Цель: запустить внутренний каталог инструкций. Пилот — 15 декабря 2026 года. Ответственный — Tester. Все суммы, события и решения здесь учебные.',
            ]);
            $common = ['scope_id' => $scope->id, 'project_id' => $project->id, 'created_by' => $user->id];
            $tasks = [
                ['Собрать каталог инструкций', 'todo', 'Подготовить перечень инструкций по серверу, поиску и резервному копированию. Критерий готовности: минимум 12 документов с владельцами.', 3],
                ['Проверить восстановление резервной копии', 'in_progress', 'Восстановить учебную базу на изолированном стенде. Целевое время восстановления — 30 минут. Не использовать production.', 4],
                ['Настроить уведомление об истечении сертификата', 'todo', 'Добавить учебное напоминание за 21 день до истечения сертификата. Проверка выполняется ежедневно в 09:00.', 4],
                ['Опубликовать инструкцию поиска', 'done', 'Инструкция должна объяснять разницу между поисковым сниппетом и чтением документа, а также запрет внешней передачи внутренних данных.', 2],
                ['Подготовить чек-лист пилота', 'todo', 'Проверить доступы, поиск по книге, ссылки на оригиналы и нейтральный режим помощника. Пилот назначен на 15 декабря.', 3],
                ['Измерить скорость поиска', 'todo', 'Замерить десять учебных запросов. Цель — медиана меньше 3 секунд, без обещания SLA.', 2],
            ];
            foreach ($tasks as $i => [$title, $status, $description, $priority]) {
                Task::firstOrCreate(['scope_id' => $scope->id, 'task_key' => 'BODEMO-'.($i + 1)], [
                    ...$common, 'number' => $i + 1, 'title' => '[ДЕМО БО] '.$title, 'description' => $description,
                    'status' => $status, 'priority' => $priority, 'assignee_id' => $user->id,
                    'due_at' => '2026-12-15 12:00:00', 'completed_at' => $status === 'done' ? '2026-12-03 12:00:00' : null,
                    'result' => $status === 'done' ? 'Учебная инструкция опубликована в книге «Эксплуатация лаборатории».' : null,
                ]);
            }
            if ($project->wasRecentlyCreated) {
                $project->update(['next_task_number' => 7]);
            }
            $book = Book::firstOrCreate(['scope_id' => $scope->id, 'slug' => 'bo-demo-operations'], [...$common, 'kind' => 'book', 'title' => '[ДЕМО БО] Эксплуатация лаборатории', 'visibility' => 'scope', 'description' => 'Учебная инструкция: резервные копии, поиск и подготовка пилота.']);
            $this->page($book, $user, 'backup', 'Резервное копирование', "# Учебный регламент\n\nРезервная копия создаётся ежедневно в 02:15. Срок хранения — 14 дней. Проверка восстановления — каждую пятницу. Целевое время восстановления — 30 минут.\n\nВладелец регламента: Tester. Это вымышленный стенд, не инструкция для production.", 1);
            $this->page($book, $user, 'search', 'Как устроен поиск', "# Поиск и чтение\n\nВнутренний поиск уважает права пользователя и настройки группы. Поиск возвращает карточки, чтение раскрывает содержимое. Сниппет внешнего поиска не заменяет прочитанный документ.\n\nЯзыковой фильтр внешнего поиска отключён. Внутренние материалы нельзя отправлять внешнему поисковику без явного запроса пользователя.", 2);
            $this->page($book, $user, 'pilot', 'Запуск пилота', "# Учебный пилот\n\nДата: 15 декабря 2026. Участники: 5 тестировщиков. Успех: каждый находит регламент резервного копирования и получает ссылку на оригинал.\n\nПеред запуском проверить чтение закрытого проекта: доступ должен быть запрещён.", 3);
            $light = Book::firstOrCreate(['scope_id' => $scope->id, 'slug' => 'bo-demo-brief'], [...$common, 'kind' => 'lightbook', 'title' => '[ДЕМО БО] Паспорт пилота', 'visibility' => 'scope', 'description' => 'Краткая карточка вымышленного пилота БО.']);
            $this->page($light, $user, 'brief', 'Паспорт пилота', "# Паспорт\n\nНазвание: Картофельная лаборатория. Старт пилота: 15 декабря 2026. Размер группы: 5 человек. Ответственный: Tester.\n\nГраницы: только чтение данных. Изменение задач и финансовых операций в пилот не входит.", 1);
            $lore = LoreEntry::firstOrCreate(['scope_id' => $scope->id, 'code' => 'BO-DEMO-READONLY'], [...$common, 'type' => 'decision', 'importance' => 'mechanic', 'criticality' => 'informational', 'visibility' => 'scope']);
            $lore->revisions()->firstOrCreate(['version' => 1], ['created_by' => $user->id, 'title' => '[ДЕМО БО] Первый пилот работает только на чтение', 'content' => 'Решение: в первом пилоте БО может искать и читать документы, но не изменять задачи, права и финансы. Причина: сначала проверяем качество поиска и соблюдение доступа. Пересмотр решения возможен после обратной связи пяти тестировщиков.', 'status' => 'active', 'effective_from' => '2026-12-01 09:00:00']);
            foreach ([['Подготовка пилота', '2026-12-10 10:00:00', 'Учебная встреча: проверить регламенты и список пяти участников.'], ['Запуск пилота', '2026-12-15 10:00:00', 'Учебный запуск. Критерий: найти инструкцию резервного копирования и назвать срок хранения.']] as [$title, $date, $content]) {
                Event::firstOrCreate(['scope_id' => $scope->id, 'project_id' => $project->id, 'title' => '[ДЕМО БО] '.$title], [...$common, 'content' => $content, 'starts_at' => $date, 'status' => 'published', 'visibility' => 'scope', 'format' => 'markdown']);
            }
            Fact::firstOrCreate(['scope_id' => $scope->id, 'project_id' => $project->id, 'label' => '[ДЕМО БО] Срок хранения резервных копий'], [...$common, 'value' => '14', 'format' => 'number', 'unit' => 'дней', 'visibility' => 'scope', 'is_sensitive' => false, 'context' => 'Вымышленный регламент лаборатории.']);
            $xml = '<mxfile><diagram id="demo" name="Учебная схема"><mxGraphModel><root><mxCell id="0"/><mxCell id="1" parent="0"/><mxCell id="2" value="Пользователь" vertex="1" parent="1"><mxGeometry x="20" y="60" width="120" height="50" as="geometry"/></mxCell><mxCell id="3" value="БО: проверка прав" vertex="1" parent="1"><mxGeometry x="210" y="60" width="160" height="50" as="geometry"/></mxCell><mxCell id="4" value="Поиск → чтение" vertex="1" parent="1"><mxGeometry x="440" y="60" width="160" height="50" as="geometry"/></mxCell><mxCell id="5" edge="1" source="2" target="3" parent="1"><mxGeometry relative="1" as="geometry"/></mxCell><mxCell id="6" edge="1" source="3" target="4" parent="1"><mxGeometry relative="1" as="geometry"/></mxCell></root></mxGraphModel></diagram></mxfile>';
            Diagram::firstOrCreate(['scope_id' => $scope->id, 'project_id' => $project->id, 'title' => '[ДЕМО БО] Как читаются внутренние данные'], [...$common, 'visibility' => 'scope', 'description' => 'Учебная цепочка: пользователь → проверка прав → поиск → чтение.', 'xml' => $xml]);
            ChatGroup::firstOrCreate(['scope_id' => $scope->id, 'user_id' => $user->id, 'title' => 'ДЕМО БО · Лаборатория'], ['project_id' => $project->id, 'sources' => null, 'web_enabled' => false, 'bo_enabled' => true, 'instructions' => 'Это учебный проект с вымышленными данными. Ищи факты во внутренних записях и давай ссылки на источники.']);
        });
        $this->command?->info('Демо-контент БО готов в BASE. Существующие записи сохранены.');
    }

    private function page(Book $book, User $user, string $slug, string $title, string $content, int $order): void
    {
        $page = $book->pages()->firstOrCreate(['slug' => $slug], ['title' => $title, 'created_by' => $user->id, 'visibility' => 'scope', 'sort_order' => $order]);
        $group = BookBlockGroup::firstOrCreate(['page_id' => $page->id, 'sort_order' => 1], ['created_by' => $user->id, 'type' => 'markdown', 'role' => 'content', 'visibility' => 'scope']);
        if ($group->wasRecentlyCreated) {
            $block = BookBlock::create(['group_id' => $group->id, 'created_by' => $user->id, 'version_number' => 1, 'title' => $title, 'content' => $content, 'search_text' => $content, 'status' => 'published', 'published_at' => now()]);
            $group->update(['master_block_id' => $block->id]);
        }
    }
}
