<?php

namespace App\Mcp\Tools;

use App\Mcp\Pages\AdminPages;
use App\Mcp\Pages\UnreadablePage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * ما يستطيع الموظف إضافته أو تعديله أو حذفه في صفحة، وحقول كل عملية.
 */
#[IsReadOnly]
#[Description('What the signed-in employee may add, edit, delete or do on a page: the buttons they see there. Without operation: the list of operations (without record_id for the page itself, with record_id for one record, with record_ids for bulk:). With operation: its fields with their current values, options and rules. An operation that opens_page may hold more operations, named like details/addDay. An operation that is not listed is not allowed for this employee. Changes nothing.')]
class ListOperationsTool extends WriteTool
{
    /**
     * Handle the tool request.
     */
    public function handle(Request $request, AdminPages $pages): Response
    {
        $validated = $request->validate($this->targetRules() + [
            'operation' => ['nullable', 'string'],
            'values' => ['nullable', 'array'],
            'search_options' => ['nullable', 'array'],
            'search_options.*' => ['required', 'string', 'max:100'],
        ]);

        try {
            return Response::json($pages->readOnly(function () use ($validated, $pages) {
                $operations = $this->operations($validated, $pages);

                if (blank($validated['operation'] ?? null)) {
                    return ['operations' => $operations->list()];
                }

                $operation = $operations->open($validated['operation']);

                // حقول تظهر بعد اختيار غيرها، كأقسام الشركة بعد اختيار الفرع
                $operation->fill($validated['values'] ?? []);

                return array_filter([
                    'label' => $operation->label,
                    'notes' => $operation->notes,
                    // أزرار أخرى في الصفحة نفسها
                    'operations' => $operations->inside($validated['operation']),
                ]) + $operation->describe($validated['search_options'] ?? []);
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
        return $this->targetSchema($schema) + [
            'operation' => $schema->string()->description('An operation from the list, to see its fields.'),
            'values' => $schema->object()->description('Field name => value, to see the fields and options that appear after choosing them. Saves nothing.'),
            'search_options' => $schema->object()->description('Field name => words, to find options of a field with too many to list, such as {"user_id": "سامر"}.'),
        ];
    }
}
