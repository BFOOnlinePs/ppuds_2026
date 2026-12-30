<?php

namespace App\Mcp\Pages;

use RuntimeException;

/**
 * طلب قراءة لا يصح (فلتر أو عمود أو عرض غير موجود)، ورسالته تصل إلى برنامج الذكاء
 * الاصطناعي ليصحّح طلبه. ما عداه من أخطاء يُسجَّل ولا يخرج نصّه.
 */
class UnreadablePage extends RuntimeException
{
}
