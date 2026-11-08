<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Scope;
use App\Models\Specification;
use App\Models\SpecificationItem;
use App\Models\SpecificationRevision;
use App\Models\SpecificationTaskLink;
use App\Models\User;
use App\Services\OfficePdfConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class SpecificationExportTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): array
    {
        $owner = User::factory()->create();
        $scope = Scope::factory()->create(['owner_id' => $owner->id]);
        $document = Specification::factory()->create(['scope_id' => $scope->id, 'number' => 4, 'created_by' => $owner->id]);
        $this->actingAs($owner)->withHeaders(['Accept' => 'application/json', 'X-App-Request' => 'Zuratax']);

        return [$document, "/api/scopes/{$scope->id}/specifications/{$document->id}", $scope];
    }

    private function documentXml(string $bytes): string
    {
        $file = tempnam(sys_get_temp_dir(), 'spec-docx-');
        file_put_contents($file, $bytes);
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($file, ZipArchive::RDONLY));
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            return $xml;
        } finally {
            unlink($file);
        }
    }

    public function test_word_exports_complete_draft_in_composition_order_without_tasks_or_comments(): void
    {
        [$document, $url] = $this->workspace();
        $root = SpecificationItem::factory()->for($document)->create(['title' => 'Приёмка резерва', 'sort_order' => 30]);
        $otherRoot = SpecificationItem::factory()->for($document)->create(['title' => 'Приложение', 'sort_order' => 10]);
        $ungrouped = SpecificationItem::factory()->for($document)->create(['title' => 'Без группы', 'parent_id' => $root->id, 'sort_order' => 1]);
        $grouped = SpecificationItem::factory()->for($document)->create([
            'title' => 'Частичная отгрузка', 'parent_id' => $root->id, 'sort_order' => 2,
            'content' => "Текст **перед** кодом.\n\n~~~sql\nSELECT 7 < 10;\n~~~\n\nТекст после кода.\n\n| Параметр | Значение |\n| --- | --- |\n| Остаток | 7 |\n",
            'acceptance_criteria' => ['Проверить остаток'],
        ]);
        $grandchild = SpecificationItem::factory()->for($document)->create(['title' => 'Ещё глубже', 'parent_id' => $grouped->id]);
        $root->update(['blocks' => [
            ['id' => (string) Str::ulid(), 'type' => 'subpoints', 'title' => 'Сценарии', 'item_ids' => [$grouped->id]],
            ['id' => (string) Str::ulid(), 'type' => 'callout', 'text' => 'Между группой и оставшимися пунктами'],
        ]]);
        $document->update(['composition' => [['id' => (string) Str::ulid(), 'type' => 'master', 'item_ids' => [$root->id, $otherRoot->id, $ungrouped->id, $grouped->id, $grandchild->id]]]]);
        $link = SpecificationTaskLink::factory()->for($grouped, 'item')->create();
        $link->task->update(['title' => 'HIDDEN-TASK-NOT-IN-EXPORT']);
        Comment::factory()->create([
            'scope_id' => $document->scope_id, 'commentable_type' => 'specification_item', 'commentable_id' => $grouped->id,
            'content' => 'HIDDEN-COMMENT-NOT-IN-EXPORT', 'created_by' => $document->created_by,
        ]);

        $download = $this->get("$url/export/docx")->assertOk()->assertDownload('SPC-4-draft-r1.docx')->assertHeader('Cache-Control', 'no-store, private');
        $xml = $this->documentXml($download->streamedContent());

        $this->assertStringContainsString('Черновик', $xml);
        $this->assertMatchesRegularExpression('/1 Приёмка резерва.*1\.1 Частичная отгрузка.*1\.1\.1 Ещё глубже.*Между группой и оставшимися пунктами.*1\.2 Без группы.*2 Приложение/su', $xml);
        $this->assertStringContainsString('SELECT 7 &lt; 10;', $xml);
        $this->assertStringContainsString('Текст после кода.', $xml);
        $this->assertStringContainsString('<w:tbl>', $xml);
        $this->assertStringContainsString('Проверить остаток', $xml);
        $this->assertStringNotContainsString('HIDDEN-', $xml);
    }

    public function test_history_export_uses_frozen_snapshot_and_rejects_another_documents_version(): void
    {
        [$document, $url] = $this->workspace();
        $item = SpecificationItem::factory()->for($document)->create(['title' => 'Пункт в утверждённой версии']);
        $version = $this->postJson("$url/approve", ['revision' => 1])->assertOk()->json('data.revisions.0.id');
        $this->postJson("$url/revise", ['revision' => 2])->assertOk();
        $item->update(['title' => 'Только в новом черновике']);
        $foreign = SpecificationRevision::factory()->create();

        $download = $this->get("$url/versions/$version/export/docx")->assertOk()->assertDownload('SPC-4-v1.docx');
        $xml = $this->documentXml($download->streamedContent());

        $this->assertStringContainsString('Утверждённая версия 1', $xml);
        $this->assertStringContainsString('1 Пункт в утверждённой версии', $xml);
        $this->assertStringNotContainsString('Только в новом черновике', $xml);
        $this->get("$url/versions/{$foreign->id}/export/docx")->assertNotFound();
    }

    public function test_reader_cannot_export_a_private_document_owned_by_someone_else(): void
    {
        [$document, $url, $scope] = $this->workspace();
        $document->update(['visibility' => 'private']);
        $reader = User::factory()->create();
        $scope->members()->create(['user_id' => $reader->id, 'role' => 'observer', 'project_access_mode' => 'all',
            'permissions' => ['allow' => ['specifier.view'], 'deny' => []]]);

        $this->actingAs($reader)->get("$url/export/docx")->assertNotFound();
    }

    public function test_pdf_returns_503_without_office_while_word_still_downloads(): void
    {
        [, $url] = $this->workspace();
        config(['filer.office_binary' => '/missing/soffice']);

        $this->get("$url/export/pdf")->assertServiceUnavailable();
        $this->get("$url/export/docx")->assertDownload('SPC-4-draft-r1.docx');
    }

    public function test_configured_libreoffice_converts_the_word_export_to_pdf(): void
    {
        if (! app(OfficePdfConverter::class)->available()) {
            $this->markTestSkipped('Requires the configured LibreOffice converter.');
        }
        [$document, $url] = $this->workspace();
        SpecificationItem::factory()->for($document)->create(['title' => 'Проверка русских букв', 'content' => '**Резерв** равен семи.']);

        $response = $this->get("$url/export/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('SPC-4-draft-r1.pdf');

        $this->assertStringStartsWith('%PDF-', $response->streamedContent());
    }
}
