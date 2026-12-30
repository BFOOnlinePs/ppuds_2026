<?php

namespace App\Mcp\Tools;

use App\Mcp\Access;
use App\Mcp\Pages\AdminPages;
use App\Mcp\Pages\PageOperations;
use App\Mcp\Pages\UnreadablePage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tool;

/**
 * أدوات الكتابة: لا تظهر ولا تعمل إلا لربط «قراءة وكتابة» (راجع App\Mcp\Access).
 */
abstract class WriteTool extends Tool
{
    public function shouldRegister(): bool
    {
        return Access::canWrite();
    }

    /** @param array{page: string, record_id?: mixed, record_ids?: ?array} $arguments */
    protected function operations(array $arguments, AdminPages $pages): PageOperations
    {
        $page = $pages->find($arguments['page']);

        if (! $page) {
            throw new UnreadablePage('No such page for this employee. Use a page name from list-pages-tool.');
        }

        $ids = $arguments['record_ids'] ?? (filled($arguments['record_id'] ?? null) ? [$arguments['record_id']] : []);

        return new PageOperations($page, array_values(array_unique(array_map(strval(...), $ids))), $pages);
    }

    /** @return array<string, list<string>> */
    protected function targetRules(): array
    {
        return [
            'page' => ['required', 'string'],
            'record_id' => ['nullable'],
            'record_ids' => ['nullable', 'array', 'max:50'],
            'record_ids.*' => ['required'],
        ];
    }

    protected function targetSchema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->string()->description('Page name from list-pages-tool, such as majors.index.')->required(),
            'record_id' => $schema->string()->description('record_id from read-page-tool. Leave it out to add a new record or to use a page without records.'),
            'record_ids' => $schema->array()->items($schema->string())->description('Two or more record ids, only for bulk: operations.'),
        ];
    }
}
