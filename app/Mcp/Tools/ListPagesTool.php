<?php

namespace App\Mcp\Tools;

use App\Mcp\Pages\AdminPages;
use App\Mcp\Pages\UnreadablePage;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Throwable;

/**
 * ما يصل إليه المستخدم في النظام بحسب صلاحياته (راجع AdminPages).
 */
#[IsReadOnly]
#[Description('List every page of the system the signed-in employee may open, by their permissions. Start here to find where something lives, then read it with read-page-tool. kind table = a list of records with filters, kind single = one page of text or fields, such as the settings or a report with its own filter fields. A page that is not listed is not allowed for this employee.')]
class ListPagesTool extends Tool
{
    /**
     * Handle the tool request.
     */
    public function handle(Request $request, AdminPages $pages): Response
    {
        return Response::json($pages->all()->map(fn(string $page, string $name) => $this->entry($page, $name, $pages))->filter()->values()->all());
    }

    /** null لصفحة تمنع هذا المستخدم عند فتحها، كقائمة الشركات لحساب الشركة. */
    private function entry(string $page, string $name, AdminPages $pages): ?array
    {
        try {
            $heading = $pages->readOnly(fn() => $pages->heading($name, $page));
        } catch (UnreadablePage) {
            return null;
        } catch (Throwable $exception) {
            // صفحة معطوبة لا تُسقط القائمة كلها
            report($exception);
            $heading = ['title' => $name, 'section' => ''];
        }

        return ['page' => $name] + $heading + ['kind' => $pages->isTable($page) ? 'table' : 'single'];
    }
}
