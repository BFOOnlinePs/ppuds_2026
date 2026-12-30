<?php

namespace App\Mcp\Tools;

use App\Mcp\Access;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * الحساب الذي سُجّل به الدخول عند الربط: بيانات المستخدم نفسه، فلا صلاحية فوق صلاحية الربط.
 */
#[IsReadOnly]
#[Description('Tell which employee account this connection is signed in with, and its roles. Use it when the user asks who they are connected as or what access this connection has; write_permission true with read only access means the employee may write but chose read only when connecting: they can connect again and choose read and write.')]
class GetConnectedAccountTool extends Tool
{
    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $user = auth()->user();

        return Response::json([
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames()->all(),
            // الكتابة تحتاج صلاحية الدور واختيارها عند الربط معاً
            'access' => Access::canWrite() ? 'read and write' : 'read only',
            'write_permission' => $user->can(Access::WRITE),
        ]);
    }
}
