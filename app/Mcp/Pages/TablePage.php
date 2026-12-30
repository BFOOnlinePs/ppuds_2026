<?php

namespace App\Mcp\Pages;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Support\Contracts\HasLabel;
use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Component;
use Livewire\Drawer\ImplicitRouteBinding;

/**
 * صفحة جدول تُقرأ كما تُعرض: استعلامها وأعمدتها وفلاترها ومجاميعها، وأزرار
 * «العرض» الظاهرة للمستخدم على كل سجل. لا يُشغَّل هنا أي زر له عملية.
 */
class TablePage
{
    private const MAX_OPTIONS = 100;

    /** سجل النشاط يحمل القيم القديمة والجديدة لكل حقل، ومنها ما لا يجوز خروجه. */
    private const SKIPPED_ACTIONS = ['info'];

    private Component&HasTable $page;

    public function __construct(string $page, private readonly AdminPages $pages)
    {
        $this->page = app('livewire')->new($page);

        // ما تفعله الصفحة عند فتحها في المتصفح: فحصها لمن يفتحها، ثم الجدول وفلاتره
        if (method_exists($this->page, 'mount')) {
            app()->call([$this->page, 'mount']);
        }

        $this->page->mountInteractsWithTable();
        $this->page->bootedInteractsWithTable();
    }

    /** @return array<string, array<string, mixed>> */
    public function filters(): array
    {
        return array_map(fn(Field $field) => array_filter([
            'label' => PageText::from($field->getLabel()),
            'type' => strtolower(class_basename($field)),
            'multiple' => $field instanceof Select && $field->isMultiple() ? true : null,
            'options' => $field instanceof Select ? $this->options($field) : null,
            'default' => $field->getState(),
        ], fn($value) => $value !== null && $value !== [] && $value !== ''), $this->filterFields());
    }

    /** @param array<string, mixed> $filters حقل الفلتر => قيمته */
    public function filter(array $filters): void
    {
        $fields = $this->filterFields();

        foreach ($filters as $name => $value) {
            if (! isset($fields[$name])) {
                throw new UnreadablePage("Unknown filter \"{$name}\". Filters of this page: " . (implode(', ', array_keys($fields)) ?: 'none') . '.');
            }

            if ($fields[$name] instanceof Select) {
                $options = $this->options($fields[$name]);
                $unknown = array_diff(Arr::wrap($value), array_keys($options));

                if ($options && $unknown && ! is_array(reset($options))) {
                    throw new UnreadablePage("Unknown value for \"{$name}\". Values: " . json_encode($options, JSON_UNESCAPED_UNICODE));
                }

                $value = $fields[$name]->isMultiple() ? Arr::wrap($value) : $value;
            }

            Arr::set($this->page->tableFilters, $name, $value);
        }
    }

    public function search(string $words): void
    {
        if (! $this->table()->isSearchable()) {
            throw new UnreadablePage('This page has no search box. Use its filters: ' . (implode(', ', array_keys($this->filterFields())) ?: 'none') . '.');
        }

        $this->page->tableSearch = $words;
    }

    public function sort(string $column, string $direction): void
    {
        $sortable = array_keys(array_filter($this->columns(), fn(Column $column) => $column->isSortable()));

        if (! in_array($column, $sortable, true)) {
            throw new UnreadablePage("Cannot sort by \"{$column}\". Sortable columns: " . (implode(', ', $sortable) ?: 'none') . '.');
        }

        $this->page->tableSortColumn = $column;
        $this->page->tableSortDirection = $direction;
    }

    /** @return array{total: int, page: int, last_page: int, columns: array, rows: array, totals: array} */
    public function rows(int $page, int $limit): array
    {
        $records = $this->page->getFilteredSortedTableQuery()->paginate(perPage: $limit, page: $page);
        $columns = $this->columns();

        return [
            'total' => $records->total(),
            'page' => $records->currentPage(),
            'last_page' => $records->lastPage(),
            'columns' => array_map(fn(Column $column) => PageText::from($column->getLabel()), $columns),
            'rows' => $records->getCollection()->map(fn(Model $record) => ['record_id' => $record->getKey()]
                + array_map(fn(Column $column) => $this->cell($column, $record), $columns))->all(),
            'totals' => $this->totals(),
        ];
    }

    /**
     * سجل واحد كما تعرضه أزرار «العرض» في صفه. السجل يؤخذ من استعلام الصفحة، فما لا
     * يظهر فيها لا يُقرأ برقمه.
     */
    public function record(string $key, ?string $view): ?array
    {
        $record = $this->page->getTableRecord($key);

        if (! $record) {
            return null;
        }

        $views = $this->views($record);
        $view ??= array_key_first($views);

        if ($view !== null && ! isset($views[$view])) {
            throw new UnreadablePage("No view \"{$view}\" for this record. Views: " . (implode(', ', array_keys($views)) ?: 'none') . '.');
        }

        return [
            'record_id' => $record->getKey(),
            'row' => $this->row($record),
            'view' => $view,
            'other_views' => array_values(array_diff(array_keys($views), [$view])),
        ] + ($view === null ? [] : $this->open($views[$view], $record));
    }

    /** @return array<string, mixed> خانات السجل كما في صفه */
    public function row(Model $record): array
    {
        return collect($this->columns())
            ->mapWithKeys(fn(Column $column) => [PageText::from($column->getLabel()) => $this->cell($column, $record)])
            ->all();
    }

    private function table(): Table
    {
        return $this->page->getTable();
    }

    /** @return array<string, Column> */
    private function columns(): array
    {
        return array_filter(
            $this->table()->getColumns(),
            fn(Column $column) => ! $column->isHidden() && ! $column instanceof ImageColumn && ! $this->pages->isSecret($column->getName()),
        );
    }

    private function cell(Column $column, Model $record): mixed
    {
        $column->record($record);
        $state = $column->getState();

        if ($column instanceof SelectColumn) {
            $state = $state instanceof \BackedEnum ? $state->value : $state;

            return $column->getOptions()[$state] ?? $state;
        }

        if (! $column instanceof TextColumn) {
            return $this->plain($state);
        }

        // العمود يقصّ النص الطويل في الشاشة فقط
        $column->limit(null)->words(null);

        // عمود لا يقبل قيمته (تاريخ قيمته "-") يُعطى كما هو ولا يوقف الصفحة
        $format = fn($value) => $this->plain(rescue(fn() => $column->formatState($value), $value, false));
        $values = array_map($format, array_filter(Arr::wrap($state), fn($value) => $value !== null));
        $text = count($values) > 1 ? implode(', ', $values) : ($values ? reset($values) : null);
        $notes = array_filter([PageText::from($column->getDescriptionAbove()), PageText::from($column->getDescriptionBelow())], 'strlen');

        return $notes ? trim($text . ' (' . implode(', ', $notes) . ')') : $text;
    }

    /** مجاميع أسفل الجدول لكل السجلات المطابقة، لا للصفحة المعروضة وحدها. */
    private function totals(): array
    {
        $query = $this->page->getAllTableSummaryQuery();
        $state = $this->page->getTableSummarySelectedState($query)[0] ?? [];
        $totals = [];

        foreach ($this->columns() as $name => $column) {
            foreach ($column->getSummarizers($query) as $summarizer) {
                $summarizer->query($query)->selectedState($state);
                $totals[$name][] = trim(PageText::from($summarizer->getLabel()) . ' ' . $this->plain($summarizer->formatState($summarizer->getState())));
            }
        }

        return array_map(fn(array $values) => implode(', ', $values), $totals);
    }

    /** @return array<string, Field> */
    private function filterFields(): array
    {
        return $this->page->getTableFiltersForm()->getFlatFields();
    }

    private function options(Select $field): array
    {
        $options = $field->getOptions();

        return count($options) > self::MAX_OPTIONS ? [] : array_map(fn($label) => is_array($label) ? $label : PageText::from($label), $options);
    }

    /**
     * ما يُفتح من الصف للعرض فقط: أزرار بنافذة بلا عملية، وروابط الأزرار والأعمدة إلى
     * صفحات يحق للمستخدم فتحها (كاسم الطالب الذي يفتح ملفه).
     *
     * @return array<string, Action|\Closure>
     */
    private function views(Model $record): array
    {
        $views = [];
        $urls = [];
        $actions = collect($this->table()->getActions())
            ->flatMap(fn(Action|ActionGroup $action) => $action instanceof ActionGroup ? $action->getFlatActions() : [$action]);

        foreach ($actions as $action) {
            if (in_array($action->getName(), self::SKIPPED_ACTIONS, true) || $action->getActionFunction()) {
                continue;
            }

            $action->record($record);

            if ($action->isHidden() || $action->isDisabled()) {
                continue;
            }

            $urls[] = $url = $action->getUrl();
            $views[$action->getName()] = $url ? $this->linkedPage($url) : $action;
        }

        foreach ($this->columns() as $name => $column) {
            $url = $column->record($record)->getUrl();
            $views[$name] ??= $url && ! in_array($url, $urls, true) ? $this->linkedPage($url) : null;
        }

        return array_filter($views);
    }

    private function open(Action|\Closure $view, Model $record): array
    {
        if ($view instanceof \Closure) {
            return $view();
        }

        $this->page->mountTableAction($view->getName(), (string) $record->getKey());
        $form = $this->page->getMountedTableActionForm();

        return array_filter([
            'title' => PageText::from($view->getModalHeading()),
            'fields' => $form ? $this->fields($form->getFlatComponents()) : null,
            'content' => $view->getModalContent() ? PageText::from($view->getModalContent()->render()) : null,
        ]);
    }

    /** @return list<array{name: string, label: string, value: mixed}> */
    private function fields(array $components): array
    {
        $fields = [];

        foreach ($components as $component) {
            $secret = $component instanceof KeyValue
                || ($component instanceof TextInput && $component->isPassword())
                || ($component instanceof Field && $this->pages->isSecret($component->getName(), $component->getStatePath()));

            // حقول المكرّر تأتي بعده واحداً واحداً
            if ($secret || $component instanceof Repeater || ! ($component instanceof Field || $component instanceof Placeholder)) {
                continue;
            }

            // حقل قيمته Enum وخياراته مصفوفة: الخيار بقيمته كما يصل المتصفح
            $state = $component instanceof Select ? $component->getState() : null;
            $chosen = array_map(fn($value) => $value instanceof \BackedEnum ? $value->value : $value, Arr::wrap($state));

            $value = match (true) {
                $component instanceof Placeholder => $component->getContent(),
                // الأسماء من قائمة الخيارات كما في المتصفح: حقل العلاقة قد يطلب اسماً مترجماً ليس عموداً في الجدول
                $component instanceof Select && $component->isMultiple() => array_values(Arr::only($component->getOptions(), $chosen) ?: $component->getOptionLabels()),
                $state instanceof \BackedEnum => $component->getOptions()[$state->value] ?? $state->value,
                $component instanceof Select => $component->getOptionLabel(),
                default => $component->getState(),
            };

            if (filled($value = $this->plain($value))) {
                $fields[] = ['name' => preg_replace('/^(mountedTableActionsData\.\d+|data)\./', '', $component->getStatePath()), 'label' => PageText::from($component->getLabel()), 'value' => $value];
            }
        }

        return $fields;
    }

    /**
     * صفحة عرض وراء رابط في الصف: صفحة Livewire بصلاحية مسارها، أو رابط موقّع ولّدته
     * الصفحة نفسها. صفحة التعديل تُقرأ حقولها ولا يُحفظ فيها شيء.
     *
     * @return (\Closure(): array)|null
     */
    private function linkedPage(string $url): ?\Closure
    {
        $route = $this->pages->route($url);

        if (! $route) {
            return null;
        }

        if ($component = $this->pages->component($route)) {
            return ! $this->pages->allows($route) ? null : function () use ($component, $route): array {
                $page = app('livewire')->new($component);
                $parameters = (new ImplicitRouteBinding(app()))->resolveAllParameters($route, $page);

                $edits = collect($this->pages->permissions($route))->contains(fn(string $permission) => str_ends_with($permission, ' Update'));
                $screen = Screen::open($component, $parameters);

                // ملف الطالب أو الشركة نموذج أيضاً: حقوله من النموذج، وما حوله (جداوله وتبويباته) من نص الصفحة
                return array_filter([
                    'fields' => $this->fields(array_merge(...array_map(fn(Form $form) => array_values($form->getFlatComponents()), $screen->forms()))),
                    'content' => $edits ? null : $screen->text(),
                ]);
            };
        }

        $signed = collect($route->gatherMiddleware())->contains(fn($middleware) => is_string($middleware) && str_starts_with($middleware, 'signed'));

        return ! $signed ? null : function () use ($route): array {
            app('router')->substituteBindings($route);
            app('router')->substituteImplicitBindings($route);
            $response = $route->run();

            return ['content' => PageText::from($response instanceof View ? $response->render() : $response->getContent())];
        };
    }

    private function plain(mixed $value): mixed
    {
        return match (true) {
            $value instanceof HasLabel => $value->getLabel(),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i'),
            $value instanceof Htmlable, is_string($value) => PageText::from($value),
            is_array($value) => array_map($this->plain(...), $value),
            is_object($value) => method_exists($value, '__toString') ? (string) $value : null,
            default => $value,
        };
    }
}
