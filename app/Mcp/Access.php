<?php

namespace App\Mcp;

/**
 * مستوى ربط الذكاء الاصطناعي. الكتابة تحتاج الاثنين معاً: صلاحية من دور الموظف، واختياره
 * «قراءة وكتابة» لهذا الربط في صفحة الموافقة. وفوقهما تبقى صلاحية كل قسم كما هي في لوحة التحكم.
 */
class Access
{
    public const CONNECT = 'AI Assistant Connect';

    public const WRITE = 'AI Assistant Write';

    public const WRITE_SCOPE = 'mcp:write';

    public static function canWrite(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->can(self::WRITE) && $user->tokenCan(self::WRITE_SCOPE);
    }
}
