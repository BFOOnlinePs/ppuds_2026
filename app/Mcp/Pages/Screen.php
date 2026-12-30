<?php

namespace App\Mcp\Pages;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;
use ReflectionMethod;

use function Livewire\on;

/**
 * صفحة Livewire مفتوحة كما في المتصفح: تُعبَّأ حقولها وتُضغط أزرارها بنفس طلبات
 * المتصفح (Livewire update)، فيعمل كل تحقق وكل صلاحية كتبها المشروع كما هي.
 */
class Screen
{
    /** النافذة المفتوحة => [دالة زر الحفظ فيها, مسار حقولها]. الأولى أقرب للمستخدم. */
    private const MODALS = [
        'mountedFormComponentActions' => ['callMountedFormComponentAction', 'mountedFormComponentActionsData'],
        'mountedTableActions' => ['callMountedTableAction', 'mountedTableActionsData'],
        'mountedTableBulkAction' => ['callMountedTableBulkAction', 'mountedTableBulkActionData'],
        'mountedActions' => ['callMountedAction', 'mountedActionsData'],
        'mountedInfolistActions' => ['callMountedInfolistAction', 'mountedInfolistActionsData'],
    ];

    /** نماذج الجدول نفسه (فلاتره وأعمدته)، ليست بيانات تُحفظ. */
    private const TABLE_STATE = ['mounted', 'table', 'toggledTable', 'selectedTable'];

    /** @var list<self> مكوّنات داخل الصفحة لها حالتها وأزرارها، كجدول داخل ملف الطالب */
    private array $children = [];

    private array $effects = [];

    private function __construct(private array $snapshot, private string $html, private Component $component) {}

    /** @param class-string<Component> $component */
    public static function open(string $component, array $parameters = []): self
    {
        $components = [];
        $html = self::watching($components, fn() => Livewire::mount($component, $parameters));
        $document = self::document($html);
        $screens = [];

        foreach (array_reverse(iterator_to_array((new DOMXPath($document))->query('//*[@*[name()="wire:snapshot"]]'))) as $element) {
            $snapshot = json_decode($element->getAttribute('wire:snapshot'), true);
            $element->removeAttribute('wire:snapshot');
            // من الداخل إلى الخارج: كل مكوّن يأخذ HTML الخاص به وحده
            $screens[] = new self($snapshot, $document->saveHTML($element), $components[$snapshot['memo']['id']]);
            $element->parentNode->removeChild($element);
        }

        $page = array_pop($screens);
        $page->children = array_reverse($screens);

        return $page;
    }

    public function component(): Component
    {
        return $this->component;
    }

    /** @return list<self> الصفحة ثم ما بداخلها */
    public function all(): array
    {
        return [$this, ...$this->children];
    }

    public function call(string $method, array $parameters = []): void
    {
        $this->update([], [['path' => '', 'method' => $method, 'params' => $parameters]]);
    }

    /** @param array<string, mixed> $values مسار الحقل => قيمته */
    public function set(array $values): void
    {
        $this->update($values, []);
    }

    /** ما يرسله الخادم للمتصفح بعد آخر طلب: تحويل، تنزيل ملف، تنبيه. */
    public function effects(): array
    {
        return $this->effects;
    }

    public function modal(): ?string
    {
        return collect(self::MODALS)->keys()->first(fn(string $property) => ! empty($this->component->{$property} ?? null));
    }

    public function submitModal(): void
    {
        $this->call(self::MODALS[$this->modal()][0]);
    }

    /** @return list<Form> نموذج النافذة المفتوحة، أو نماذج الصفحة إن لم تكن نافذة */
    public function forms(): array
    {
        if (! $this->component instanceof HasForms) {
            return [];
        }

        $modal = $this->modal();
        $forms = (fn() => $this->getCachedForms())->call($this->component);

        return array_values(array_filter($forms, fn(Form $form) => $modal
            ? str_starts_with((string) $form->getStatePath(), self::MODALS[$modal][1])
            : ! Str::startsWith((string) $form->getStatePath(), self::TABLE_STATE)));
    }

    /** نص الصفحة وما بداخلها كما يقرؤه المستخدم. */
    public function text(): string
    {
        return implode("\n", array_filter(array_map(fn(self $screen) => PageText::from($screen->html), $this->all())));
    }

    /**
     * الأزرار الظاهرة في الصفحة (wire:click وwire:submit) التي تستدعي كود المشروع أو تفتح
     * نافذة. أزرار الإطار نفسه (ترتيب، صفحات، طيّ) ليست عمليات.
     *
     * @return array<string, array{method: string, parameters: array, label: string, on: string, confirm: string, submits: bool}>
     */
    public function buttons(): array
    {
        $document = self::document($this->html);
        $buttons = [];

        foreach ((new DOMXPath($document))->query('//*[@*[starts-with(name(), "wire:click") or starts-with(name(), "wire:submit")]]') as $element) {
            $expression = trim(self::attribute($element, 'wire:click') ?? self::attribute($element, 'wire:submit'));
            $call = self::parseCall($expression);

            if (! $call || app(AdminPages::class)->isSignInButton($expression) || $element->hasAttribute('disabled') || isset($buttons[$expression]) || ! $this->isProjectButton(...$call)) {
                continue;
            }

            $row = (new DOMXPath($document))->query('ancestor::tr[1]', $element)->item(0);
            $buttons[$expression] = [
                'method' => $call[0],
                'parameters' => $call[1],
                'label' => $this->buttonLabel($element) ?: Str::headline($call[0]),
                'on' => $row ? Str::limit(PageText::from($document->saveHTML($row)), 150) : '',
                'confirm' => (string) self::attribute($element, 'wire:confirm'),
                'submits' => $element->nodeName === 'form',
            ];
        }

        return $buttons;
    }

    /**
     * خانات كتبها المشروع بـ wire:model خارج نماذج Filament (رد التذكرة، أسعار الفروع).
     *
     * @return array<string, array{label: string, type: string, value: mixed, options: array}>
     */
    public function inputs(): array
    {
        if ($this->modal()) {
            return [];
        }

        $document = self::document($this->html);
        $formPaths = array_map(fn(Form $form) => $form->getStatePath() . '.', $this->forms());
        $inputs = [];

        foreach ((new DOMXPath($document))->query('//input|//textarea|//select') as $element) {
            $model = self::attribute($element, 'wire:model');
            $type = $element->nodeName === 'input' ? strtolower($element->getAttribute('type') ?: 'text') : $element->nodeName;

            if (! $model || in_array($type, ['password', 'file', 'hidden'], true) || $element->hasAttribute('disabled') || $element->hasAttribute('readonly')
                || Str::startsWith($model, [...self::TABLE_STATE, ...$formPaths]) || app(AdminPages::class)->isSecret($model)) {
                continue;
            }

            $options = [];
            foreach ($element->nodeName === 'select' ? $element->getElementsByTagName('option') : [] as $option) {
                $options[$option->getAttribute('value')] = PageText::from($option->textContent);
            }

            $inputs[$model] = [
                'label' => $this->inputLabel($document, $element) ?: $model,
                'type' => $type,
                'value' => data_get($this->component, $model),
                'options' => $options,
            ];
        }

        return $inputs;
    }

    private function update(array $updates, array $calls): void
    {
        $components = [];
        // طلب متصفح في نظر Livewire: بدونه الحفظ الذي يحوّل لصفحة القائمة يقطع الطلب كله
        request()->headers->set('X-Livewire', '1');

        try {
            [$snapshot, $this->effects] = self::watching($components, fn() => app('livewire')->update($this->snapshot, $updates, $calls));
        } finally {
            request()->headers->remove('X-Livewire');
        }

        // كما يعود من المتصفح: JSON لا كائنات PHP، وإلا لا يطابق توقيع Livewire
        $this->snapshot = json_decode(json_encode($snapshot), true);
        $this->html = $this->effects['html'] ?? $this->html;
        $this->component = $components[$this->component->getId()];
    }

    /** كائنات المكوّنات بعد عرضها: منها تُقرأ النماذج والحقول. */
    private static function watching(array &$components, \Closure $run): mixed
    {
        $stop = on('dehydrate', function (Component $component) use (&$components): void {
            $components[$component->getId()] = $component;
        });

        try {
            return $run();
        } finally {
            $stop();
        }
    }

    private function isProjectButton(string $method, array $parameters): bool
    {
        if (in_array($method, ['mountAction', 'mountInfolistAction', 'mountTableAction', 'mountFormComponentAction'], true)) {
            return true;
        }

        return method_exists($this->component, $method)
            && ($reflection = new ReflectionMethod($this->component, $method))->isPublic()
            && ! str_contains(str_replace('\\', '/', (string) $reflection->getFileName()), '/vendor/');
    }

    private function buttonLabel(DOMElement $element): string
    {
        $text = '';
        foreach ($element->nodeName === 'form' ? $element->getElementsByTagName('button') : [$element] as $button) {
            foreach ($button->childNodes as $child) {
                $text .= $button->ownerDocument->saveHTML($child);
            }
        }

        return PageText::from($text) ?: $element->getAttribute('title') ?: $element->getAttribute('aria-label');
    }

    private function inputLabel(DOMDocument $document, DOMElement $element): string
    {
        $path = new DOMXPath($document);

        if ($cell = $path->query('ancestor::td[1]', $element)->item(0)) {
            $row = $path->query('ancestor::tr[1]', $element)->item(0);
            $position = (int) $path->evaluate('count(preceding-sibling::td|preceding-sibling::th)', $cell) + 1;
            $heading = $path->query("ancestor::table[1]//thead//tr[1]/*[$position]", $element)->item(0);

            return implode(' / ', array_filter([PageText::from($path->query('td|th', $row)->item(0)?->textContent), PageText::from($heading?->textContent)]));
        }

        $id = $element->getAttribute('id');
        $label = $id ? $path->query('//label[@for="' . $id . '"]')->item(0) : $path->query('ancestor::label[1]', $element)->item(0);

        return PageText::from($label?->textContent) ?: $element->getAttribute('aria-label') ?: $element->getAttribute('placeholder');
    }

    private static function attribute(DOMElement $element, string $name): ?string
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->nodeName === $name || str_starts_with($attribute->nodeName, $name . '.')) {
                return $attribute->nodeValue;
            }
        }

        return null;
    }

    /**
     * اسم الدالة ومعاملاتها كما كتبها المتصفح: deleteMeal(12) أو mountAction('add', JSON.parse('...')).
     * أي شيء آخر (كود JavaScript) ليس زراً نشغّله.
     *
     * @return array{0: string, 1: array}|null
     */
    private static function parseCall(string $expression): ?array
    {
        if (! preg_match('/^([A-Za-z_]\w*)\s*(?:\((.*)\))?;?$/s', $expression, $match)) {
            return null;
        }

        $value = <<<'REGEX'
            JSON\.parse\('((?:[^'\\]|\\.)*)'\)|'((?:[^'\\]|\\.)*)'|"((?:[^"\\]|\\.)*)"|(-?\d+(?:\.\d+)?|true|false|null)
            REGEX;
        $rest = trim($match[2] ?? '');
        $parameters = [];

        while ($rest !== '') {
            if (! preg_match('/^(?:' . trim($value) . ')\s*(?:,\s*|$)/s', $rest, $part, PREG_UNMATCHED_AS_NULL)) {
                return null;
            }

            $parameters[] = match (true) {
                $part[1] !== null => json_decode(self::unquote($part[1]), true),
                ($part[2] ?? $part[3]) !== null => self::unquote($part[2] ?? $part[3]),
                default => json_decode($part[4]),
            };
            $rest = substr($rest, strlen($part[0]));
        }

        return [$match[1], $parameters];
    }

    private static function unquote(string $text): string
    {
        $text = str_replace("\\'", "'", $text);

        return json_decode('"' . preg_replace('/(?<!\\\\)"/', '\\"', $text) . '"') ?? $text;
    }

    private static function document(string $html): DOMDocument
    {
        $document = new DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($errors);

        return $document;
    }
}
