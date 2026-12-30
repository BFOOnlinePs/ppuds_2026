<?php

namespace App\Mcp\Pages;

/**
 * صفحة بلا جدول، كالإعدادات أو تقرير له حقول تصفية: حقولها ونصها.
 */
class SinglePage
{
    /** @param array<string, mixed> $values حقول التصفية في الصفحة، تُعبَّأ قبل قراءة نصها */
    public static function read(string $page, AdminPages $pages, array $values = [], int $number = 1): array
    {
        $screen = Screen::open($page);
        $fields = new ScreenFields($screen, $pages);

        if ($values) {
            $fields->fill($values);
        }

        if ($number > 1 && method_exists($page, 'gotoPage')) {
            $screen->call('gotoPage', [$number]);
        }

        return array_filter($fields->describe()) + ['content' => $screen->text()];
    }
}
