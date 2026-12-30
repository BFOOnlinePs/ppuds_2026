<?php

namespace App\Mcp\Tools;

use App\Mcp\Pages\AdminPages;
use App\Mcp\Pages\TablePage;
use App\Mcp\Pages\UnreadablePage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * الخطوة الأولى من كل تعديل: تعبئة الحقول وعرض ما سيتغير، بلا حفظ. ترجع رمز تأكيد
 * يستعمله ConfirmOperationTool مرة واحدة خلال عشر دقائق.
 */
#[IsReadOnly]
#[Description('Step 1 of every change. Fills the fields of an operation and returns exactly what would change (before and after), what else would be saved, any errors, and a confirmation_code. Saves nothing. Then show the changes to the user in plain words, and call confirm-operation-tool only after they clearly agree.')]
class PrepareOperationTool extends WriteTool
{
    public const CACHE = 'mcp-operation:';

    private const MINUTES = 10;

    /**
     * Handle the tool request.
     */
    public function handle(Request $request, AdminPages $pages): Response
    {
        $validated = $request->validate($this->targetRules() + [
            'operation' => ['required', 'string'],
            'values' => ['nullable', 'array'],
        ]);
        $values = $validated['values'] ?? [];

        try {
            $prepared = $pages->readOnly(function () use ($validated, $values, $pages) {
                $operations = $this->operations($validated, $pages);
                $operation = $operations->open($validated['operation']);

                if (! $operation->isPressable()) {
                    throw new UnreadablePage('This page has several buttons, choose one: ' . implode(', ', array_column($operations->inside($validated['operation']), 'operation')) . '.');
                }

                $operation->fill($values);
                $record = $operations->record();

                return [
                    'operation' => $operation->label,
                    'record' => $record ? (new TablePage($pages->find($validated['page']), $pages))->row($record) : null,
                    'records' => count($validated['record_ids'] ?? []) ?: null,
                    'changes' => $operation->changes($values),
                    'also_saved' => $record ? null : $operation->kept(),
                    'warning' => $operation->destructive ? implode(' ', $operation->notes) ?: 'This removes or cancels something.' : null,
                    'notes' => $operation->destructive ? null : $operation->notes,
                    'errors' => $operation->errors(),
                    'fingerprint' => $operation->fingerprint($values),
                ];
            });
        } catch (UnreadablePage $exception) {
            return Response::error($exception->getMessage());
        }

        $fingerprint = $prepared['fingerprint'];
        $prepared = array_filter($prepared, fn($value) => $value !== null && $value !== []);
        unset($prepared['fingerprint']);

        if (isset($prepared['errors'])) {
            return Response::json($prepared + ['next' => 'Nothing was saved. Fix the errors and prepare again.']);
        }

        $code = Str::random(24);
        Cache::put(self::CACHE . $code, [
            'user' => auth()->id(),
            'arguments' => $validated,
            'fingerprint' => $fingerprint,
        ], now()->addMinutes(self::MINUTES));

        return Response::json($prepared + [
            'confirmation_code' => $code,
            'next' => 'Nothing is saved yet. Show these changes to the user and ask for their approval, then call confirm-operation-tool with the code within ' . self::MINUTES . ' minutes.',
        ]);
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->targetSchema($schema) + [
            'operation' => $schema->string()->description('An operation from list-operations-tool.')->required(),
            'values' => $schema->object()->description('Field name => new value, only the fields to change. A select takes its option key. A list field takes the whole list: {"key": "existing key", ...changed fields} to keep an item, no key for a new one; items left out are removed.'),
        ];
    }
}
