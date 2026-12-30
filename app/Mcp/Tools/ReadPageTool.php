<?php

namespace App\Mcp\Tools;

use App\Mcp\Pages\AdminPages;
use App\Mcp\Pages\SinglePage;
use App\Mcp\Pages\TablePage;
use App\Mcp\Pages\UnreadablePage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * قراءة أي صفحة يحق للمستخدم فتحها: السجلات والفلاتر والمجاميع كما في الشاشة.
 */
#[IsReadOnly]
#[Description('Read one page from list-pages-tool: its records as shown on the screen, how many match, the totals over all matching records, and, when no filters are given, the filters it accepts. Narrow the records with search, filters and sort instead of reading every page. A page of kind single returns its text and fields; if it is a report, pass its own fields as filters. Open one record with read-record-tool and its record_id.')]
class ReadPageTool extends Tool
{
    private const MAX_LIMIT = 50;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, AdminPages $pages): Response
    {
        $validated = $request->validate([
            'page' => ['required', 'string'],
            'search' => ['nullable', 'string', 'max:200'],
            'filters' => ['nullable', 'array'],
            'sort' => ['nullable', 'string'],
            'direction' => ['nullable', 'in:asc,desc'],
            'page_number' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_LIMIT],
        ]);

        $page = $pages->find($validated['page']);

        if (! $page) {
            return Response::error('No such page for this employee. Use a page name from list-pages-tool.');
        }

        try {
            if (! $pages->isTable($page)) {
                return Response::json($pages->readOnly(fn() => $pages->heading($validated['page'], $page) + SinglePage::read($page, $pages, $validated['filters'] ?? [], $validated['page_number'] ?? 1)));
            }

            return Response::json($pages->readOnly(function () use ($page, $pages, $validated) {
                $table = new TablePage($page, $pages);
                $filters = $table->filters();
                $table->filter($validated['filters'] ?? []);

                if (filled($validated['search'] ?? null)) {
                    $table->search($validated['search']);
                }

                if (filled($validated['sort'] ?? null)) {
                    $table->sort($validated['sort'], $validated['direction'] ?? 'asc');
                }

                return $pages->heading($validated['page'], $page)
                    + $table->rows($validated['page_number'] ?? 1, $validated['limit'] ?? 20)
                    // قائمة الفلاتر طويلة: مرة واحدة عند أول قراءة
                    + (isset($validated['filters']) || ($validated['page_number'] ?? 1) > 1 ? [] : ['available_filters' => $filters]);
            }));
        } catch (UnreadablePage $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->string()->description('Page name from list-pages-tool, such as students.index.')->required(),
            'search' => $schema->string()->description('Words for the search box of the page.'),
            'filters' => $schema->object()->description('Filter name => value, with the names and option keys in available_filters, such as {"status.status": 3}. A select without options takes the record_id from the page of that thing. For a page of kind single: its field names.'),
            'sort' => $schema->string()->description('Column name from columns.'),
            'direction' => $schema->string()->enum(['asc', 'desc']),
            'page_number' => $schema->integer()->min(1),
            'limit' => $schema->integer()->min(1)->max(self::MAX_LIMIT)->description('Records per page, default 20.'),
        ];
    }
}
