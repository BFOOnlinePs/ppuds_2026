<?php

namespace App\Providers;

use App\Mcp\Access;
use App\Mcp\OAuth\ApproveAuthorizationController;
use App\Mcp\OAuth\AuthorizationController;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController as PassportApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Passport;
use Livewire\Livewire;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Registration any application services.
     */
    public function register(): void
    {
        $this->app->register(\L5Swagger\L5SwaggerServiceProvider::class);

        // قبل boot: مسارات Passport تُسجَّل فيه. الربط بالمتصفح وحده، بلا رمز جهاز.
        Passport::$deviceCodeGrantEnabled = false;

        // اختيار «قراءة فقط» أو «قراءة وكتابة» في صفحة الموافقة (App\Mcp\Access)
        $this->app->bind(PassportAuthorizationController::class, AuthorizationController::class);
        $this->app->bind(PassportApproveAuthorizationController::class, ApproveAuthorizationController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Replace wirechat's "new chat/group" modals with versions that enforce
        // the application's chat contact rules (ChatContactService).
        Livewire::component('wirechat.new.chat', \App\Livewire\Wirechat\NewChat::class);
        Livewire::component('wirechat.new.group', \App\Livewire\Wirechat\NewGroup::class);

        // ربط برامج الذكاء الاصطناعي بحساب المستخدم (routes/ai.php)
        Passport::authorizationView(fn(array $parameters) => view('mcp.authorize', $parameters));
        Passport::tokensCan(Passport::$scopes + [Access::WRITE_SCOPE => 'Change data in the system']);
        Passport::tokensExpireIn(now()->addDay());
        Passport::refreshTokensExpireIn(now()->addDays(30));
    }
}
