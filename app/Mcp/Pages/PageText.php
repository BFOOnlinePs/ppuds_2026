<?php

namespace App\Mcp\Pages;

use DOMDocument;
use DOMNode;
use DOMXPath;
use Illuminate\Contracts\Support\Htmlable;

/**
 * النص المقروء من HTML صفحة أو خانة، بلا أزرار ولا أكواد: سطر لكل عنصر، و| بين خانات الجدول.
 */
class PageText
{
    private const SKIPPED = ['script', 'style', 'svg', 'template', 'button', 'select', 'noscript', 'head', 'title', 'form'];

    private const INLINE = ['span', 'a', 'b', 'strong', 'i', 'em', 'small', 'bdi', 'label', 'u', 'mark', 'sup', 'sub', 'time'];

    public static function from(string|Htmlable|null $html): string
    {
        $html = $html instanceof Htmlable ? $html->toHtml() : (string) $html;

        // تنسيق العملة والأرقام بالعربية يكتبها ٤٥٫٠٠، والحساب عليها يحتاج 45.00
        $html = strtr($html, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => ',']);

        if (! preg_match('/[<&]/', $html)) {
            return trim($html);
        }

        $document = new DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($errors);

        foreach (iterator_to_array((new DOMXPath($document))->query('//comment()')) as $comment) {
            $comment->parentNode->removeChild($comment);
        }

        self::fillInputs($document);

        $lines = array_map(
            fn(string $line) => trim(preg_replace(['/\s+/u', '/^(\s*\|)+|(\|\s*)+$/u'], [' ', ''], $line)),
            explode("\n", self::text($document->documentElement)),
        );

        return implode("\n", array_filter($lines, fn(string $line) => $line !== ''));
    }

    /**
     * خانات الإدخال المربوطة بـ wire:model فارغة في HTML، وقيمها في حالة الصفحة
     * (wire:snapshot)، كأسعار الفروع. تُكتب قيمتها مكانها ليقرأها النص.
     */
    private static function fillInputs(DOMDocument $document): void
    {
        foreach (iterator_to_array((new DOMXPath($document))->query('//input[not(@type="password")]|//textarea')) as $input) {
            $model = collect($input->attributes)->first(fn($attribute) => str_starts_with($attribute->nodeName, 'wire:model'))?->nodeValue;
            $owner = $model ? (new DOMXPath($document))->query('ancestor::*[@*[name()="wire:snapshot"]][1]', $input)->item(0) : null;

            if (! $owner || app(AdminPages::class)->isSecret($model)) {
                continue;
            }

            $value = data_get(self::plainState(json_decode($owner->getAttribute('wire:snapshot'), true)['data'] ?? []), $model);

            if (is_scalar($value) && ! is_bool($value) && $value !== '') {
                $input->parentNode->insertBefore($document->createTextNode(' ' . $value . ' '), $input);
            }
        }
    }

    /** Livewire يحفظ كل مصفوفة زوجاً: [القيم، {"s": "arr"}]. */
    private static function plainState(mixed $state): mixed
    {
        if (! is_array($state)) {
            return $state;
        }

        if (count($state) === 2 && array_is_list($state) && is_array($state[1]) && isset($state[1]['s'])) {
            return self::plainState($state[0]);
        }

        return array_map(self::plainState(...), $state);
    }

    private static function text(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return preg_replace('/\s+/u', ' ', $node->textContent);
        }

        $tag = strtolower($node->nodeName);

        if (in_array($tag, self::SKIPPED, true)) {
            return '';
        }

        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= self::text($child);
        }

        return match (true) {
            $tag === 'br' => "\n",
            in_array($tag, ['td', 'th'], true) => str_replace("\n", ' ', $text) . ' | ',
            in_array($tag, self::INLINE, true) => $text . ' ',
            default => "\n" . $text . "\n",
        };
    }
}
