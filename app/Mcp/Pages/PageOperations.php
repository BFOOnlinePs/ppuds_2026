<?php

namespace App\Mcp\Pages;

use Filament\Actions\MountableAction;
use Filament\Actions\StaticAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Contracts\Editable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * ما يستطيع الموظف فعله في صفحة: الأزرار الظاهرة له فيها وحدها، بصلاحياتها المكتوبة عليها.
 * زر جديد في لوحة التحكم يصل وحده، بلا كود هنا.
 *
 * اسم العملية: create أو edit (زر الجدول)، column:status (خانة تُعدَّل في الصف)،
 * bulk:delete (على عدة سجلات)، details/addDay (زر داخل صفحة يفتحها زر).
 */
class PageOperations
{
    private const MAX_RECORDS = 50;

    private Screen $screen;

    private ?Model $record = null;

    /** @param list<string> $recordIds */
    public function __construct(private readonly string $page, private readonly array $recordIds, private readonly AdminPages $pages)
    {
        $this->screen = Screen::open($page);

        if (! $recordIds) {
            return;
        }

        if (! $pages->isTable($page)) {
            throw new UnreadablePage('This page has no records: call it without record_id.');
        }

        if (count($recordIds) > self::MAX_RECORDS) {
            throw new UnreadablePage('At most ' . self::MAX_RECORDS . ' records at a time.');
        }

        foreach ($recordIds as $id) {
            $this->record = $this->screen->component()->getTableRecord($id)
                ?? throw new UnreadablePage("Record {$id} is not on this page. Find it with read-page-tool.");
        }
    }

    public function record(): ?Model
    {
        return count($this->recordIds) === 1 ? $this->record : null;
    }

    /** @return list<array{operation: string, label: string, on?: string, destructive?: bool, opens_page?: bool}> */
    public function list(): array
    {
        return $this->summaries($this->entries());
    }

    /** @return list<array> أزرار داخل صفحة يفتحها زر، حين تكون أكثر من واحد */
    public function inside(string $operation): array
    {
        $entry = $this->entries()[Str::before($operation, '/')] ?? null;

        if (! isset($entry['open']) || str_contains($operation, '/')) {
            return [];
        }

        $buttons = $this->buttons($entry['open']());

        return count($buttons) > 1 ? $this->summaries(Arr::prependKeysWith($buttons, $operation . '/')) : [];
    }

    /** يفتح العملية جاهزة للتعبئة، بلا تنفيذ. */
    public function open(string $operation): Operation
    {
        [$name, $button] = [Str::before($operation, '/'), str_contains($operation, '/') ? Str::after($operation, '/') : null];
        $entries = $this->entries();
        $entry = $entries[$name] ?? $entries[$operation] ?? throw new UnreadablePage("No operation \"{$operation}\" here for this employee. Operations: " . (implode(', ', array_keys($entries)) ?: 'none') . '.');

        if (! isset($entry['open'])) {
            return $this->press($entry, ownsPage: count($entries) === 1);
        }

        $screen = $entry['open']();
        $buttons = $this->buttons($screen);
        $button ??= $this->mainButton($buttons);

        if ($button === null) {
            return new Operation($screen, null, $entry['label'], false, [], false, true);
        }

        return $this->press(
            ['label' => $entry['label'] . (count($buttons) > 1 ? ' / ' . ($buttons[$button]['label'] ?? '') : '')]
                + ($buttons[$button] ?? throw new UnreadablePage("No button \"{$button}\" on that page. Buttons: " . (implode(', ', array_keys($buttons)) ?: 'none') . '.')),
            ownsPage: $button === $this->mainButton($buttons),
        );
    }

    /** زر الصفحة: الوحيد فيها، أو زر حفظ نموذجها وإن كان بجانب حقوله أزرار مساعدة (إضافة مدينة). */
    private function mainButton(array $buttons): ?string
    {
        $submits = array_filter($buttons, fn(array $button) => $button['submits']);

        return match (1) {
            count($buttons) => array_key_first($buttons),
            count($submits) => array_key_first($submits),
            default => null,
        };
    }

    /** @return array<string, array> اسم العملية => كيف تُفتح */
    private function entries(): array
    {
        if (! $this->screen->component() instanceof HasTable) {
            return $this->buttons($this->screen);
        }

        return match (count($this->recordIds)) {
            0 => $this->actions($this->flat($this->table()->getHeaderActions()), null) + $this->screenButtons(),
            1 => $this->actions($this->flat($this->table()->getActions()), $this->record) + $this->columns(),
            default => $this->bulkActions(),
        };
    }

    /** @param list<Action> $actions */
    private function actions(array $actions, ?Model $record): array
    {
        $entries = [];
        $opened = [];

        foreach ($actions as $action) {
            $record && $action->record($record);

            if ($action->isHidden() || $action->isDisabled() || $this->pages->isSignInButton($action->getName())) {
                continue;
            }

            $entry = $this->actionEntry($action);

            // زر له رابط يفتحه المتصفح ولو كانت له عملية (زر «إضافة» الجاهز له الاثنان)
            if ($action->getUrl()) {
                if ($page = $this->pages->resolve($action->getUrl())) {
                    $opened[] = $action->getUrl();
                    $entries[$action->getName()] = $entry + ['open' => fn() => Screen::open(...$page)];
                }
            } elseif ($action->getActionFunction()) {
                $entries[$action->getName()] = $entry + $this->mounting('mountTableAction', [$action->getName(), $record ? (string) $record->getKey() : null], fn() => $this->screen->component()->mountedTableActionShouldOpenModal($action));
            }
        }

        // رابط في خانة يفتح صفحة لا زر لها، كاسم الطالب إلى ملفه
        foreach ($record ? $this->table()->getColumns() : [] as $name => $column) {
            $url = $column->isHidden() ? null : $column->record($record)->getUrl();

            if ($url && ! in_array($url, $opened, true) && $page = $this->pages->resolve($url)) {
                $entries[$name] ??= ['label' => PageText::from($column->getLabel()), 'destructive' => false, 'open' => fn() => Screen::open(...$page)];
            }
        }

        return $entries;
    }

    private function bulkActions(): array
    {
        $entries = [];

        foreach ($this->table()->getFlatBulkActions() as $action) {
            if ($action->isHidden() || $action->isDisabled() || ! $action->getActionFunction()) {
                continue;
            }

            $entries['bulk:' . $action->getName()] = $this->actionEntry($action)
                + $this->mounting('mountTableBulkAction', [$action->getName(), $this->recordIds], fn() => $this->screen->component()->mountedTableBulkActionShouldOpenModal($action));
        }

        return $entries;
    }

    /** الخانات التي تُعدَّل في الصف نفسه: حالة مساق، مشرف تسجيل. */
    private function columns(): array
    {
        $entries = [];

        foreach ($this->table()->getColumns() as $name => $column) {
            if (! $column instanceof Editable || ! $column instanceof Column || $column->isHidden() || $column->record($this->record)->isDisabled()) {
                continue;
            }

            $options = method_exists($column, 'getOptions') ? array_map(PageText::from(...), $column->getOptions()) : null;
            $state = $column->getState();
            $entries["column:{$name}"] = [
                'label' => PageText::from($column->getLabel()),
                'destructive' => false,
                'input' => [
                    'label' => PageText::from($column->getLabel()),
                    'type' => $options === null ? 'toggle' : 'select',
                    'value' => $state instanceof \BackedEnum ? $state->value : $state,
                    'options' => $options ?? [1 => __('Yes'), 0 => __('No')],
                ],
                'press' => fn(Screen $screen, array $values) => $screen->call('updateTableColumnState', [$name, (string) $this->record->getKey(), $options === null
                    ? filter_var($values['value'], FILTER_VALIDATE_BOOL)
                    : $values['value']]),
            ];
        }

        return $entries;
    }

    /** أزرار كتبها المشروع في صفحة الجدول نفسها خارج الجدول. */
    private function screenButtons(): array
    {
        return array_filter($this->buttons($this->screen), fn(array $button) => ! str_starts_with($button['method'] ?? '', 'mountTable') && $button['screen'] === $this->screen);
    }

    /** @return array<string, array> الأزرار الظاهرة في صفحة مفتوحة وفي الجداول التي بداخلها */
    private function buttons(Screen $page): array
    {
        $entries = [];

        foreach ($page->all() as $index => $screen) {
            foreach ($screen->buttons() as $expression => $button) {
                $entry = [
                    'label' => $button['label'],
                    'on' => $button['on'],
                    'method' => $button['method'],
                    'screen' => $screen,
                    'destructive' => (bool) preg_match('/delete|remove|destroy|cancel/i', $button['method']),
                    'notes' => array_filter([$button['confirm']]),
                    'fields' => true,
                    'submits' => $button['submits'],
                ];

                if (str_starts_with($button['method'], 'mount')) {
                    $action = rescue(fn() => $this->buttonAction($screen, $button['method'], $button['parameters']), report: false);

                    if (! $action || ! $action[0]->getActionFunction() || $action[0]->isHidden() || $action[0]->isDisabled()) {
                        continue;
                    }

                    $entry = array_merge($entry, $this->actionEntry($action[0]), $this->mounting($button['method'], $button['parameters'], $action[1]));
                } else {
                    $entry['press'] = fn(Screen $screen) => $screen->call($button['method'], $button['parameters']);
                }

                $entries[($index ? "#{$index}:" : '') . $expression] = $entry;
            }
        }

        return $entries;
    }

    /**
     * زر النافذة نفسه، وهل يفتح نافذة أم ينفّذ فوراً.
     *
     * @return array{0: MountableAction, 1: \Closure(): bool}|null
     */
    private function buttonAction(Screen $screen, string $method, array $parameters): ?array
    {
        $component = $screen->component();

        if ($method === 'mountTableAction') {
            $action = $component->getTable()->getAction($parameters[0]) ?? collect($this->flat($component->getTable()->getHeaderActions()))->first(fn(Action $action) => $action->getName() === $parameters[0]);
            filled($parameters[1] ?? null) && $action?->record($component->getTableRecord((string) $parameters[1]));

            return $action ? [$action, fn() => $component->mountedTableActionShouldOpenModal($action)] : null;
        }

        if ($method === 'mountAction') {
            $action = $component->getAction($parameters[0])?->arguments($parameters[1] ?? []);

            return $action ? [$action, fn() => $component->mountedActionShouldOpenModal($action)] : null;
        }

        if ($method === 'mountInfolistAction') {
            $action = $component->getInfolist($parameters[2])?->getComponent($parameters[1])?->getAction($parameters[0]);

            return $action ? [$action, fn() => $this->opensModal($component, $action)] : null;
        }

        foreach ($screen->forms() as $form) {
            $field = $form->getComponent($parameters[0]);

            // أزرار القوائم (إضافة، حذف، ترتيب) تُستعمل من خلال حقل القائمة
            if ($field && ! $field instanceof Repeater && $action = $field->getAction($parameters[1])) {
                return [$action->arguments($parameters[2] ?? []), fn() => $this->opensModal($component, $action)];
            }
        }

        return null;
    }

    /** نافذة زر داخل نموذج: حسابها في Filament يحتاج الزر مضغوطاً، والضغط قد ينفّذ. */
    private function opensModal(HasForms $component, MountableAction $action): bool
    {
        return $action->shouldOpenModal(fn() => count($action->getForm(Form::make($component))?->getComponents() ?? []) > 0);
    }

    /**
     * زر له نافذة: تُفتح للتعبئة، والضغط هو زر الحفظ فيها. زر بلا نافذة ينفّذ عند ضغطه، فلا يُضغط هنا.
     */
    private function mounting(string $method, array $parameters, \Closure $opensModal): array
    {
        return [
            'opensModal' => $opensModal,
            'mount' => fn(Screen $screen) => $screen->call($method, $parameters),
        ];
    }

    private function press(array $entry, bool $ownsPage): Operation
    {
        $screen = $entry['screen'] ?? $this->screen;
        $modal = isset($entry['opensModal']) && $entry['opensModal']();

        if ($modal) {
            $entry['mount']($screen);

            if (! $screen->modal()) {
                throw new UnreadablePage('This button did not open its window. Read the record again: it may have changed.');
            }
        }

        return new Operation(
            $screen,
            $modal ? fn(Screen $screen) => $screen->submitModal() : ($entry['press'] ?? $entry['mount']),
            $entry['label'],
            $entry['destructive'],
            array_values($entry['notes'] ?? []),
            $modal || $ownsPage,
            $modal || ($entry['fields'] ?? false),
            $entry['input'] ?? null,
        );
    }

    private function actionEntry(MountableAction $action): array
    {
        return [
            'label' => $this->label($action),
            'destructive' => $action->getColor() === 'danger' || str_contains(strtolower($action->getName()), 'delete'),
            'notes' => array_filter([
                $action->hasCustomModalHeading() ? PageText::from($action->getModalHeading()) : '',
                $action->hasModalDescription() ? PageText::from($action->getModalDescription()) : '',
            ]),
        ];
    }

    private function label(StaticAction $action): string
    {
        return PageText::from($action->getLabel()) ?: PageText::from($action->getTooltip()) ?: __(Str::headline($action->getName()));
    }

    /** @return list<Action> */
    private function flat(array $actions): array
    {
        return collect($actions)->flatMap(fn($action) => $action instanceof ActionGroup ? $action->getFlatActions() : [$action])->values()->all();
    }

    private function table(): Table
    {
        return $this->screen->component()->getTable();
    }

    private function summaries(array $entries): array
    {
        return array_values(array_map(fn(string $name, array $entry) => array_filter([
            'operation' => $name,
            'label' => $entry['label'],
            'on' => $entry['on'] ?? null,
            'destructive' => $entry['destructive'] ?? false,
            'opens_page' => isset($entry['open']),
        ]), array_keys($entries), $entries));
    }
}
