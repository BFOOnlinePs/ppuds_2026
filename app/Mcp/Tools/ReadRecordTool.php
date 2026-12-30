<?php

namespace App\Mcp\Tools;

use App\Mcp\Pages\AdminPages;
use App\Mcp\Pages\TablePage;
use App\Mcp\Pages\UnreadablePage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * تفاصيل سجل واحد: ما تفتحه أزرار «العرض» في صفه، بصلاحية كل زر.
 */
#[IsReadOnly]
#[Description('Open one record of a table page, as its view buttons do: the file of a student, a company or a supervisor, a training plan, a placement, a survey and so on. other_views names more views of the same record; pass one as view to open it (edit shows every field of the record; nothing can be saved here). Lists inside a file show their first page only: for all of them read the page of that list, filtered by the name.')]
class ReadRecordTool extends Tool
{
    /**
     * Handle the tool request.
     */
    public function handle(Request $request, AdminPages $pages): Response
    {
        $validated = $request->validate([
            'page' => ['required', 'string'],
            'record_id' => ['required'],
            'view' => ['nullable', 'string'],
        ]);

        $page = $pages->find($validated['page']);

        if (! $page || ! $pages->isTable($page)) {
            return Response::error('No such table page for this employee. Use a page name from list-pages-tool.');
        }

        try {
            $record = $pages->readOnly(fn() => (new TablePage($page, $pages))->record((string) $validated['record_id'], $validated['view'] ?? null));
        } catch (UnreadablePage $exception) {
            return Response::error($exception->getMessage());
        }

        return $record ? Response::json($record) : Response::error('Record not found on this page.');
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->string()->description('Page name from list-pages-tool.')->required(),
            'record_id' => $schema->string()->description('record_id of the row from read-page-tool.')->required(),
            'view' => $schema->string()->description('A name from other_views. Leave out for the main view.'),
        ];
    }
}
