<?php

namespace App\Mcp\Pages;

use Filament\Forms\ComponentContainer;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * حقول النافذة أو الصفحة المفتوحة: وصفها، وتعبئتها بالترتيب الذي يعبّئها به الموظف
 * (الحقل الحيّ أولاً لأنه يُظهر حقولاً أو يحسب قيماً)، وقيمها قبل التعبئة وبعدها.
 */
class ScreenFields
{
    private const MAX_OPTIONS = 60;

    private const MAX_FOUND = 30;

    public function __construct(private readonly Screen $screen, private readonly AdminPages $pages) {}

    /**
     * @param  array<string, string>  $search  حقل => كلمات للبحث في خياراته
     * @return array{fields: list<array>, panel_only: list<string>}
     */
    public function describe(array $search = []): array
    {
        $panelOnly = [];
        $fields = $this->describeNodes($this->nodes($panelOnly), $search);

        foreach ($this->screen->inputs() as $name => $input) {
            $fields[] = array_filter(['name' => $name] + $input, fn($value) => $value !== null && $value !== []);
        }

        return ['fields' => $fields, 'panel_only' => array_values(array_unique($panelOnly))];
    }

    /**
     * القيم الحالية مسطّحة، وعناصر القوائم برقمها لا بمفتاحها العشوائي.
     *
     * @return array<string, array{label: string, value: mixed, moment: bool}> اسم الحقل => قيمته كما تُقرأ
     */
    public function values(): array
    {
        $values = $this->flatten($this->nodes());

        foreach ($this->screen->inputs() as $name => $input) {
            $value = $input['options'][(string) (is_scalar($input['value']) ? $input['value'] : '')] ?? $input['value'];
            $values[$name] = ['label' => $input['label'], 'value' => $value, 'moment' => false];
        }

        return $values;
    }

    /** @param array<string, mixed> $values */
    public function fill(array $values): void
    {
        $inputs = array_intersect_key($values, $this->screen->inputs());
        $pending = array_diff_key($values, $inputs);
        $chosen = [];

        while ($pending) {
            $nodes = $this->flatNodes($this->nodes());
            $names = array_values(array_intersect(array_keys($nodes), array_keys($pending)));

            if (! $names) {
                throw new UnreadablePage('Unknown fields: ' . implode(', ', array_keys($pending)) . '. Fields: ' . (implode(', ', [...array_keys($nodes), ...array_keys($this->screen->inputs())]) ?: 'none') . '. Password, key and file fields can only be filled in the admin panel.');
            }

            $batch = [];
            foreach ($names as $name) {
                $node = $nodes[$name];

                if ($node['component'] instanceof Repeater) {
                    // عناصر القائمة تُضاف وتُحذف بأزرارها، ثم تصير حقولها مثل غيرها
                    if (! $batch) {
                        $pending = $this->arrangeItems($name, $node['component'], $pending[$name]) + Arr::except($pending, [$name]);
                    }

                    break;
                }

                $live = $node['component']->isLive() || $node['component']->isLiveOnBlur() || $node['component']->isLiveDebounced();

                if ($live && $batch) {
                    break;
                }

                $batch[$node['component']->getStatePath()] = $this->accept($name, $node, $pending[$name]);
                $chosen[] = $name;
                unset($pending[$name]);

                if ($live) {
                    break;
                }
            }

            if ($batch) {
                $this->screen->set($batch);
            }
        }

        foreach ($inputs as $name => $value) {
            if (! is_scalar($value) && $value !== null) {
                throw new UnreadablePage("Field \"{$name}\" takes one value.");
            }
        }

        if ($inputs) {
            $this->screen->set($inputs);
        }

        $this->checkChoices($chosen);
    }

    /** @return array<string, list<string>> أخطاء التحقق من النماذج نفسها، بلا حفظ */
    public function errors(): array
    {
        $errors = [];

        foreach ($this->screen->forms() as $form) {
            try {
                $form->validate();
            } catch (ValidationException $exception) {
                $errors += $exception->errors();
            }
        }

        return $this->labelled($errors);
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<string>>
     */
    public function labelled(array $errors): array
    {
        $names = [];
        foreach ($this->flatNodes($this->nodes()) as $name => $node) {
            $names[$node['component']->getStatePath()] = $name;
        }

        return collect($errors)->mapWithKeys(fn(array $messages, string $path) => [$names[$path] ?? Str::after($path, 'data.') => array_map(PageText::from(...), $messages)])->all();
    }

    /**
     * شجرة الحقول الظاهرة. الحقول ذات المسار الواحد (صلاحيات الدور موزعة على مربعات) حقل واحد.
     *
     * @return array<string, array{component: Field, options: ?array, label: string, items?: array, schema?: array}>
     */
    private function nodes(array &$panelOnly = []): array
    {
        $forms = $this->screen->forms();
        $nodes = [];

        foreach ($forms as $form) {
            $base = count($forms) === 1 && filled($form->getStatePath()) ? $form->getStatePath() . '.' : '';
            $nodes += $this->containerNodes($form, $base, $panelOnly);
        }

        return $nodes;
    }

    private function containerNodes(ComponentContainer $container, string $base, array &$panelOnly): array
    {
        $nodes = [];

        foreach ($container->getComponents() as $component) {
            // قائمة كاملة قد تكون ممنوعة، كقواعد دخول كل دور
            if ($component instanceof Repeater && $this->isPanelOnly($component)) {
                $panelOnly[] = $this->label($component);

                continue;
            }

            if ($component instanceof Repeater) {
                $path = $component->getStatePath() . '.';
                $items = [];
                foreach ($component->getChildComponentContainers() as $key => $item) {
                    $items[$key] = $this->containerNodes($item, $base, $panelOnly);
                }

                $nodes[Str::after($component->getStatePath(), $base)] = [
                    'component' => $component,
                    'label' => $this->label($component),
                    'options' => null,
                    'items' => $items,
                    // حقول عنصر جديد، قبل إضافته
                    'schema' => rescue(function () use ($component, $path, &$panelOnly) {
                        return $this->containerNodes($component->getChildComponentContainer(), $path, $panelOnly);
                    }, [], false),
                ];

                continue;
            }

            if (! $component instanceof Field) {
                foreach ($component->getChildComponentContainers() as $child) {
                    $nodes = $this->merge($nodes, $this->containerNodes($child, $base, $panelOnly));
                }

                continue;
            }

            // «تحديد الكل» في الأدوار مربع يعبّئ حقل الصلاحيات، وقيمته نفسها لا تُحفظ
            if ($component instanceof Hidden || $component instanceof ViewField || str_starts_with($component->getName(), 'select_all')) {
                continue;
            }

            if ($this->isPanelOnly($component)) {
                $panelOnly[] = $this->label($component);

                continue;
            }

            $nodes = $this->merge($nodes, [Str::after($component->getStatePath(), $base) => [
                'component' => $component,
                'label' => $this->label($component),
                'options' => $this->options($component),
            ]]);
        }

        return $nodes;
    }

    private function merge(array $nodes, array $more): array
    {
        foreach ($more as $name => $node) {
            if (isset($nodes[$name]) && $node['options'] !== null) {
                $nodes[$name]['options'] = ($nodes[$name]['options'] ?? []) + $node['options'];
                $nodes[$name]['label'] = $this->nameLabel($node['component']);
            } else {
                $nodes[$name] ??= $node;
            }
        }

        return $nodes;
    }

    /** كلمات السر والمفاتيح وإعدادات الدخول والملفات: لا تُقرأ هنا ولا تُكتب. */
    private function isPanelOnly(Field $component): bool
    {
        return $component instanceof BaseFileUpload
            || $component instanceof KeyValue
            || ($component instanceof TextInput && $component->isPassword())
            || $this->pages->isSecret($component->getName(), $component->getStatePath());
    }

    /** @return array<string, array> كل حقل بمساره، وحقول عناصر القوائم معه */
    private function flatNodes(array $nodes): array
    {
        $flat = [];
        foreach ($nodes as $name => $node) {
            $flat[$name] = $node;
            foreach ($node['items'] ?? [] as $item) {
                $flat += $this->flatNodes($item);
            }
        }

        return $flat;
    }

    private function flatten(array $nodes, string $path = '', string $nameOf = '', string $labelOf = ''): array
    {
        $values = [];
        foreach ($nodes as $fullName => $node) {
            $name = $nameOf . Str::after($fullName, $path);
            $label = $labelOf . ($node['label'] ?: Str::headline(Str::afterLast($name, '.')));

            if (! array_key_exists('items', $node)) {
                $values[$name] = [
                    'label' => $label,
                    'value' => $this->text($node),
                    'moment' => in_array(class_basename($node['component']), ['DatePicker', 'DateTimePicker', 'TimePicker'], true),
                ];

                continue;
            }

            $number = 0;
            foreach ($node['items'] as $key => $item) {
                $number++;
                $values += $this->flatten($item, "{$fullName}.{$key}.", "{$name}.{$number}.", "{$label} #{$number} / ");
            }
        }

        return $values;
    }

    private function describeNodes(array $nodes, array $search): array
    {
        $fields = [];

        foreach ($nodes as $name => $node) {
            $component = $node['component'];

            if (array_key_exists('items', $node)) {
                $fields[] = [
                    'name' => $name,
                    'label' => $node['label'],
                    'type' => 'list',
                    'can_add' => $component->isAddable(),
                    'can_remove' => $component->isDeletable(),
                    'item_fields' => $this->describeNodes($node['schema'], $search),
                    'items' => collect($node['items'])->map(fn(array $item, string|int $key) => ['key' => (string) $key] + collect($item)
                        ->mapWithKeys(fn(array $field, string $path) => [Str::after($path, "{$name}.{$key}.") => array_key_exists('items', $field)
                            ? $this->describeNodes([$path => $field], $search)[0]['items']
                            : $this->raw($field)])->all())->values()->all(),
                ];

                continue;
            }

            $options = $node['options'];
            $words = $search[$name] ?? $search[Str::afterLast($name, '.')] ?? null;
            $many = $options !== null && count($options) > self::MAX_OPTIONS;

            $fields[] = array_filter([
                'name' => $name,
                'label' => $node['label'],
                'type' => Str::snake(class_basename($component)),
                'value' => $this->raw($node),
                'value_text' => $options !== null ? $this->text($node) : null,
                'required' => $component->isRequired() ?: null,
                'read_only' => $this->isReadOnly($component) ?: null,
                'multiple' => $this->isMultiple($component) ?: null,
                'options' => $words !== null ? $this->findOptions($node, $words) : ($many ? null : $options),
                'options_note' => match (true) {
                    $words !== null => null,
                    $many => 'Too many options to list. Call again with search_options {"' . Str::afterLast($name, '.') . '": "words"}.',
                    $options === [] => 'No options yet: they depend on another field (send it in values) or on a search (search_options).',
                    default => null,
                },
                'help' => PageText::from(rescue(fn() => $component->getHelperText(), report: false)) ?: null,
            ], fn($value) => $value !== null);
        }

        return $fields;
    }

    /** يرجع حقول العناصر بمساراتها الكاملة لتُعبَّأ بعد إضافة العناصر الجديدة وحذف الناقصة. */
    private function arrangeItems(string $name, Repeater $list, mixed $items): array
    {
        if (! is_array($items) || ! array_is_list($items) || collect($items)->contains(fn($item) => ! is_array($item))) {
            throw new UnreadablePage("Field \"{$name}\" takes a list of objects: keep an existing item by its \"key\", leave the key out for a new item. Items left out are removed.");
        }

        $current = array_map(strval(...), array_keys($list->getState() ?? []));
        $kept = array_map(strval(...), array_values(array_filter(array_column($items, 'key'), 'filled')));

        if ($unknown = array_diff($kept, $current)) {
            throw new UnreadablePage("Unknown item keys in \"{$name}\": " . implode(', ', $unknown) . '. Keys: ' . (implode(', ', $current) ?: 'none') . '.');
        }

        foreach (array_diff($current, $kept) as $key) {
            $this->pressListButton($name, 'delete', ['item' => $key]);
        }

        $filled = [];
        foreach ($items as $item) {
            $key = (string) ($item['key'] ?? '');

            if ($key === '') {
                $before = $this->itemKeys($name);
                $this->pressListButton($name, 'add');
                $key = (string) collect($this->itemKeys($name))->diff($before)->first();
            }

            foreach (Arr::except($item, ['key']) as $field => $value) {
                $filled["{$name}.{$key}.{$field}"] = $value;
            }
        }

        return $filled;
    }

    private function pressListButton(string $name, string $button, array $arguments = []): void
    {
        $before = $this->itemKeys($name);
        $this->screen->call('mountFormComponentAction', [$this->flatNodes($this->nodes())[$name]['component']->getKey(), $button, $arguments]);

        // قائمة تطلب تأكيداً قبل الحذف
        if ($this->screen->modal() === 'mountedFormComponentActions') {
            $this->screen->submitModal();
        }

        if ($this->itemKeys($name) === $before) {
            throw new UnreadablePage($button === 'add' ? "Items cannot be added to \"{$name}\" here." : "Items of \"{$name}\" cannot be removed here.");
        }
    }

    /** @return list<string> */
    private function itemKeys(string $name): array
    {
        return array_map(strval(...), array_keys($this->flatNodes($this->nodes())[$name]['component']->getState() ?? []));
    }

    private function accept(string $name, array $node, mixed $value): mixed
    {
        $component = $node['component'];

        if ($this->isReadOnly($component)) {
            throw new UnreadablePage("Field \"{$name}\" is read-only: the system calculates it or this employee may not change it.");
        }

        if ($component instanceof Toggle || $component instanceof Checkbox) {
            return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
                ?? throw new UnreadablePage("Field \"{$name}\" takes true or false.");
        }

        if ($node['options'] !== null) {
            $values = $value === null || $value === '' ? [] : Arr::wrap($value);

            if (! $this->isMultiple($component) && count($values) > 1) {
                throw new UnreadablePage("Field \"{$name}\" takes one option.");
            }

            $values = array_map(fn($choice) => $this->option($name, $node, $choice), array_values($values));

            return $this->isMultiple($component) ? $values : ($values[0] ?? null);
        }

        if ($component instanceof TagsInput) {
            return array_values(array_map(strval(...), array_filter(Arr::wrap($value), is_scalar(...))));
        }

        // خريطة الموقع قيمتها {lat, lng}، وما عداها قيمة واحدة
        if (is_array($value) && ! is_array($component->getState())) {
            throw new UnreadablePage("Field \"{$name}\" takes one value, not a list.");
        }

        return $value;
    }

    /** الخيار بمفتاحه، أو باسمه الكامل إن كان وحيداً. */
    private function option(string $name, array $node, mixed $choice): mixed
    {
        if (! is_scalar($choice)) {
            throw new UnreadablePage("Field \"{$name}\" takes option keys.");
        }

        $choice = is_bool($choice) ? (int) $choice : $choice;

        if (array_key_exists($choice, $node['options'])) {
            return $choice;
        }

        if (count($keys = array_keys($node['options'], (string) $choice, true)) === 1) {
            return $keys[0];
        }

        if ($node['component'] instanceof Select && $node['component']->isSearchable() && $node['options'] === []) {
            return $choice; // خياراته تأتي بالبحث، ويُتحقق منها بعد التعبئة (checkChoices)
        }

        throw new UnreadablePage("Unknown option \"{$choice}\" for \"{$name}\"." . (count($node['options']) <= self::MAX_OPTIONS
            ? ' Options: ' . json_encode($node['options'], JSON_UNESCAPED_UNICODE)
            : ' Look it up with search_options.'));
    }

    /** @param list<string> $names */
    private function checkChoices(array $names): void
    {
        foreach (array_intersect_key($this->flatNodes($this->nodes()), array_flip($names)) as $name => $node) {
            $select = $node['component'];

            if (! $select instanceof Select || $node['options'] !== [] || blank($select->getState())) {
                continue;
            }

            $values = Arr::wrap($select->getState());
            $labels = rescue(fn() => $select->isMultiple() ? $select->getOptionLabels() : array_filter([$values[0] => $select->getOptionLabel()], fn($label) => filled($label) && (string) $label !== (string) $values[0]), [], false);

            if (count($labels) < count($values)) {
                throw new UnreadablePage("Unknown option for \"{$name}\". Look it up with search_options.");
            }
        }
    }

    private function findOptions(array $node, string $words): array
    {
        $found = array_filter($node['options'] ?? [], fn(string $label) => mb_stripos($label, $words) !== false);

        if (! $found && $node['component'] instanceof Select) {
            $found = rescue(fn() => $node['component']->getSearchResults($words), [], false);
        }

        return array_map(PageText::from(...), array_slice($found, 0, self::MAX_FOUND, true));
    }

    /** @return array<string|int, string>|null null لحقل بلا خيارات */
    private function options(Component $component): ?array
    {
        if (! method_exists($component, 'getOptions')) {
            return null;
        }

        $options = [];
        foreach ($component->getOptions() as $key => $label) {
            // خيارات مجموعة تحت عناوين
            $options += is_array($label) ? array_map(PageText::from(...), $label) : [$key => PageText::from($label)];
        }

        return $options;
    }

    private function isMultiple(Component $component): bool
    {
        return class_basename($component) === 'CheckboxList' || (method_exists($component, 'isMultiple') && $component->isMultiple());
    }

    private function isReadOnly(Component $component): bool
    {
        return $component->isDisabled() || (method_exists($component, 'isReadOnly') && $component->isReadOnly());
    }

    private function label(Component $component): string
    {
        return PageText::from(rescue(fn() => $component->getLabel(), report: false)) ?: PageText::from(method_exists($component, 'getPlaceholder') ? $component->getPlaceholder() : null)
            ?: $this->nameLabel($component);
    }

    /** حقل بلا عنوان، كصلاحيات الدور المكتوب عنوانها على كل قسم منها. */
    private function nameLabel(Component $component): string
    {
        return $component instanceof Field ? __(Str::headline($component->getName())) : '';
    }

    /** القيمة كما تُكتب في الحقل. */
    private function raw(array $node): mixed
    {
        $component = $node['component'];
        $plain = fn(mixed $value) => match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_object($value) => method_exists($value, '__toString') ? (string) $value : null,
            default => $value,
        };

        $value = $component->getState();

        return is_array($value) ? array_map($plain, $value) : $plain($value);
    }

    /** القيمة كما يقرأها الموظف: اسم الخيار لا رقمه. */
    private function text(array $node): mixed
    {
        $value = $this->raw($node);

        if ($node['options'] === null) {
            return is_string($value) ? PageText::from($value) : $value;
        }

        $select = $node['component'];
        $names = $node['options'];

        if ($names === [] && $select instanceof Select && filled($value)) {
            $names = rescue(fn() => $select->isMultiple() ? $select->getOptionLabels() : [$value => $select->getOptionLabel()], [], false);
        }

        $name = fn($key) => $names[$key instanceof HasLabel ? $key->getLabel() : $key] ?? $key;

        return is_array($value) ? array_values(array_map($name, $value)) : (filled($value) ? $name(is_bool($value) ? (int) $value : $value) : null);
    }
}
