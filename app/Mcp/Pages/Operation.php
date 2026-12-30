<?php

namespace App\Mcp\Pages;

use Closure;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Masmerise\Toaster\LivewireRelay;
use Masmerise\Toaster\Toast;
use Masmerise\Toaster\Toaster;

/**
 * زر واحد مفتوح وجاهز: حقوله، وما سيتغير، ثم ضغطه. الفتح والتعبئة لا يحفظان شيئاً.
 */
class Operation
{
    /** @var array<string, array{label: string, value: mixed, moment: bool}> */
    private array $before;

    private ScreenFields $fields;

    /**
     * @param  (Closure(Screen, array): void)|null  $press  null لصفحة فيها أكثر من زر ولم يُحدَّد أحدها
     * @param  list<string>  $notes  ما تقوله نافذة التأكيد
     */
    public function __construct(
        private readonly Screen $screen,
        private readonly ?Closure $press,
        public readonly string $label,
        public readonly bool $destructive,
        public readonly array $notes,
        private readonly bool $ownsPage,
        private readonly bool $hasFields,
        private readonly ?array $input = null,
        AdminPages $pages = new AdminPages(),
    ) {
        $this->fields = new ScreenFields($screen, $pages);
        $this->before = $hasFields && ! $input ? $this->fields->values() : [];
    }

    public function isPressable(): bool
    {
        return $this->press !== null;
    }

    public function describe(array $search = []): array
    {
        return match (true) {
            $this->input !== null => ['fields' => [['name' => 'value', 'required' => true] + $this->input]],
            $this->hasFields => array_filter($this->fields->describe($search)),
            default => ['fields' => []],
        };
    }

    public function fill(array $values): void
    {
        if ($this->input !== null) {
            if (array_keys($values) !== ['value'] || ! is_scalar($values['value'])) {
                throw new UnreadablePage('This operation takes one field: value.');
            }

            return;
        }

        if ($values && ! $this->hasFields) {
            throw new UnreadablePage('This operation has no fields: call it without values.');
        }

        if ($values) {
            $this->fields->fill($values);
        }
    }

    /**
     * أخطاء النموذج قبل الحفظ. صفحة فيها عدة نماذج وأزرار لا يُعرف أيها يخص الزر، فيتحقق الزر نفسه عند ضغطه.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->hasFields && $this->input === null && $this->ownsPage ? $this->fields->errors() : [];
    }

    /** @return list<array{field: string, label: string, before: mixed, after: mixed}> */
    public function changes(array $values): array
    {
        if ($this->input !== null) {
            return [['field' => 'value', 'label' => $this->input['label'], 'before' => $this->choice($this->input['value']), 'after' => $this->choice($values['value'])]];
        }

        $after = $this->hasFields ? $this->fields->values() : [];
        $changes = [];

        foreach ($this->before + $after as $name => $field) {
            $old = $this->before[$name]['value'] ?? null;
            $new = $after[$name]['value'] ?? null;

            if ($this->same($old, $new)) {
                continue;
            }

            $change = ['field' => $name, 'label' => $field['label']];

            // قائمة طويلة كصلاحيات الدور: ما زاد وما نقص يكفي
            $changes[] = $change + (is_array($old) && is_array($new) && array_is_list($old) && array_is_list($new) && count($old) + count($new) > 10
                ? ['added' => array_values(array_diff($new, $old)), 'removed' => array_values(array_diff($old, $new))]
                : ['before' => $old, 'after' => $new]);
        }

        return $changes;
    }

    /** @return array<string, mixed> قيم ستُحفظ ولم يغيّرها الطلب، كحالة التسجيل الافتراضية عند إضافته */
    public function kept(): array
    {
        if (! $this->hasFields || $this->input !== null) {
            return [];
        }

        return collect($this->fields->values())
            ->filter(fn(array $field, string $name) => filled($field['value']) && $this->same($this->before[$name]['value'] ?? null, $field['value']))
            ->mapWithKeys(fn(array $field) => [$field['label'] => $field['value']])
            ->all();
    }

    /**
     * بصمة ما عُرض على المستخدم: عند التنفيذ يجب أن تطابق، وإلا تغيّر شيء بينهما. الأوقات
     * التي لم يطلبها («الآن» الافتراضية) تتغير كل ثانية فلا تدخل فيها.
     */
    public function fingerprint(array $values): string
    {
        $moments = array_keys(array_filter($this->hasFields && $this->input === null ? $this->fields->values() : [], fn(array $field) => $field['moment']));
        $changes = array_filter($this->changes($values), fn(array $change) => ! in_array($change['field'], $moments, true) || array_key_exists($change['field'], $values));

        return hash('sha256', json_encode([$this->label, array_values($changes)]));
    }

    /** @return array{done: bool, messages: list<string>, errors: array, open_link?: string, note?: string} */
    public function run(array $values): array
    {
        ($this->press)($this->screen, $values);

        $component = $this->screen->component();
        $effects = $this->screen->effects();
        [$messages, $failed] = $this->messages($effects);
        $errors = $this->fields->labelled($component->getErrorBag()->toArray());
        $returned = $effects['returns'][0] ?? null;

        if (is_array($returned) && isset($returned['error'])) {
            $errors['value'][] = PageText::from($returned['error']);
        }

        $link = $effects['redirect'] ?? null;
        $outside = $link && ! in_array(parse_url($link, PHP_URL_HOST), [null, parse_url(url('/'), PHP_URL_HOST)], true);

        return array_filter([
            // نافذة بقيت مفتوحة بعد زر الحفظ: أوقفها الكود ولم يحفظ
            'done' => ! $errors && ! $failed && ! $this->screen->modal(),
            'messages' => $messages,
            'errors' => $errors,
            'open_link' => $outside ? $link : null,
            'note' => isset($effects['download']) ? 'This button downloads a file: open it in the admin panel.' : null,
        ], fn($value) => $value !== null && $value !== []);
    }

    /** @return array{0: list<string>, 1: bool} رسائل الصفحة بأنواعها الثلاثة، وهل بينها رسالة فشل */
    private function messages(array $effects): array
    {
        $messages = [];
        $failed = false;

        // ما خرج مع الصفحة، وما بقي لأن الزر حوّل لصفحة أخرى
        $toasts = [
            ...array_column(array_filter($effects['dispatches'] ?? [], fn(array $event) => $event['name'] === LivewireRelay::EVENT), 'params'),
            ...array_map(fn(Toast $toast) => $toast->toArray(), Toaster::release()),
        ];

        foreach ($toasts as $toast) {
            $messages[] = $toast['message'];
            $failed = $failed || $toast['type'] === 'error';
        }

        foreach (Session::pull('filament.notifications', []) as $notification) {
            $messages[] = trim(PageText::from($notification['title'] ?? '') . ': ' . PageText::from($notification['body'] ?? ''), ': ');
            $failed = $failed || ($notification['status'] ?? null) === 'danger';
        }

        foreach ($effects['xjs'] ?? [] as $script) {
            if (preg_match('/const options = (\{.*\})$/m', $script['expression'] ?? '', $match) && $options = json_decode($match[1], true)) {
                $messages[] = trim(($options['title'] ?? '') . ': ' . ($options['text'] ?? ''), ': ');
                $failed = $failed || ($options['icon'] ?? null) === 'error';
            }
        }

        return [array_values(array_filter($messages)), $failed];
    }

    private function choice(mixed $value): mixed
    {
        $value = $value instanceof \BackedEnum ? $value->value : $value;

        return $this->input['options'][is_bool($value) ? (int) $value : (string) $value] ?? $value;
    }

    private function same(mixed $old, mixed $new): bool
    {
        if (blank($old) && blank($new) || $old === $new) {
            return true;
        }

        return is_scalar($old) && is_scalar($new) && ((string) $old === (string) $new || (is_numeric($old) && is_numeric($new) && (float) $old === (float) $new));
    }
}
