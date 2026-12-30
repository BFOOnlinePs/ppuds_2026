<?php

use App\Mcp\Servers\PpudsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// روابط اكتشاف OAuth وتسجيل برامج الذكاء الاصطناعي نفسها. مفتوحة بلا دخول، فلها حدّ طلبات.
Route::middleware('throttle:60,1')->group(function () {
    Mcp::oauthRoutes();
});

// الدخول بحساب المستخدم (OAuth، ومنه بوابة الجامعة)، ولا يتصل إلا من له صلاحية AI Assistant Connect.
// لا خادم محلي (Mcp::local): يعمل بلا مستخدم فيتجاوز كل الصلاحيات.
Mcp::web('/mcp', PpudsServer::class)
    ->middleware(['auth:mcp', 'can:AI Assistant Connect', 'throttle:120,1'])
    ->name('mcp');
