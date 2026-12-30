<?php

namespace App\Mcp\Pages;

use Closure;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Drawer\ImplicitRouteBinding;
use Modules\Core\Services\SidebarService;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * صفحات لوحة التحكم التي يفتحها المستخدم، من مساراتها وصلاحياتها نفسها
 * (->can('...') في web.php). صفحة جديدة تصل إلى برامج الذكاء
 * الاصطناعي وحدها، بلا كود هنا: يكفي مسارها وصلاحيتها.
 */
class AdminPages
{
    /**
     * حقول لا تخرج أبداً ولو عرضتها الصفحة ولا تُكتب: كلمات السر والمفاتيح، وإعدادات تسجيل
     * الدخول كلها (بوابة الجامعة Keycloak والرموز وQR) وبوابة الرسائل. خطأ فيها يفتح النظام
     * لغير أهله أو يغلقه على الجميع، فمكانها لوحة التحكم.
     */
    private const SECRET = '/secret|token|password|credential|private|api[_\s-]?key|(^|\.)(keycloak|auth|sms|otp)_|login_(method|mode)/i';

    /** رمز QR الشخصي يُدخل من يمسحه باسم صاحبه، فأزراره ككلمة السر: من لوحة التحكم وحدها. */
    private const SIGN_IN_BUTTON = '/qr_?code/i';

    /** محادثات الموظف مع مساعد النظام نفسه، ليست بيانات عمل. */
    private const HIDDEN = ['ai-assistant.index'];

    /** @return Collection<string, class-string<Component>> اسم المسار => الصفحة */
    public function all(): Collection
    {
        return collect(app('router')->getRoutes()->getRoutesByName())
            ->filter(fn(Route $route) => in_array('GET', $route->methods(), true)
                && $route->parameterNames() === []
                && $this->allows($route))
            ->except(self::HIDDEN)
            // صفحات الإضافة يفتحها زر «إضافة» في صفحة جدولها
            ->reject(fn(Route $route) => collect($this->permissions($route))->contains(fn(string $permission) => str_ends_with($permission, ' Create')))
            ->map(fn(Route $route) => $this->component($route))
            ->filter();
    }

    public function find(string $name): ?string
    {
        return $this->all()->get($name);
    }

    public function isTable(string $page): bool
    {
        return is_subclass_of($page, HasTable::class);
    }

    /**
     * اسم الصفحة وقسمها كما يقرؤهما المستخدم في القائمة الجانبية. وما ليس فيها يُسمّى من
     * مسار التنقل أعلى الصفحة.
     *
     * @return array{title: string, section: string}
     */
    public function heading(string $name, string $page): array
    {
        $component = app('livewire')->new($page);

        // صفحة تمنع هذا المستخدم عند فتحها تتوقف هنا
        if (method_exists($component, 'mount')) {
            app()->call([$component, 'mount']);
        }

        $item = $this->sidebar()->get($name);
        $breadcrumbs = $item ? [] : ($component->render()->layoutConfig?->params['breadcrumbs'] ?? []);

        return [
            'title' => $item ? __($item['title']) : (PageText::from(end($breadcrumbs)['title'] ?? '') ?: $name),
            'section' => __($item['section'] ?? Str::between($page, 'Modules\\', '\\Livewire')),
        ];
    }

    /** @return Collection<string, array> اسم المسار => بنده في القائمة الجانبية */
    private function sidebar(): Collection
    {
        return once(fn() => collect(app(SidebarService::class)->all())
            ->flatMap(fn(array $item) => array_map(fn(array $child) => ['section' => $item['section']] + $child, $item['children'] ?? [$item]))
            ->keyBy('route'));
    }

    /** @return class-string<Component>|null */
    public function component(Route $route): ?string
    {
        $class = Str::before((string) $route->getAction('controller'), '@');

        return is_subclass_of($class, Component::class) ? ltrim($class, '\\') : null;
    }

    /**
     * صلاحيات المسار كلها عند المستخدم. مسار بلا صلاحية لا يُفتح هنا: لا نعرف لمن هو.
     */
    public function allows(Route $route): bool
    {
        $permissions = $this->permissions($route);

        return $permissions !== [] && collect($permissions)->every(fn(string $permission) => (bool) auth()->user()?->can($permission));
    }

    /**
     * الصفحة وراء رابط في لوحة التحكم، إن كان للمستخدم أن يفتحها.
     *
     * @return array{0: class-string<Component>, 1: array}|null الصفحة ومعاملات مسارها
     */
    public function resolve(string $url): ?array
    {
        $route = $this->route($url);
        $component = $route ? $this->component($route) : null;

        if (! $component || ! $this->allows($route)) {
            return null;
        }

        return [$component, (new ImplicitRouteBinding(app()))->resolveAllParameters($route, app('livewire')->new($component))];
    }

    /** المسار وراء رابط من روابط النظام نفسه. */
    public function route(string $url): ?Route
    {
        $request = Request::create($url);

        if ($request->getHost() !== parse_url(url('/'), PHP_URL_HOST)) {
            return null;
        }

        return rescue(fn() => clone app('router')->getRoutes()->match($request), report: false);
    }

    /** @return list<string> */
    public function permissions(Route $route): array
    {
        return collect($route->gatherMiddleware())
            ->filter(fn($middleware) => is_string($middleware) && str_starts_with($middleware, 'can:'))
            ->map(fn(string $middleware) => Str::before(Str::after($middleware, 'can:'), ','))
            ->values()
            ->all();
    }

    public function isSecret(?string ...$names): bool
    {
        return collect($names)->contains(fn(?string $name) => $name !== null && preg_match(self::SECRET, $name));
    }

    public function isSignInButton(string $name): bool
    {
        return (bool) preg_match(self::SIGN_IN_BUTTON, $name);
    }

    /**
     * القراءة داخل معاملة تُلغى دائماً: حتى لو كتبت صفحة شيئاً أثناء عرضها لا يبقى.
     * وصفحة تمنع المستخدم عند فتحها (abort) تمنعه هنا أيضاً.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function readOnly(Closure $read): mixed
    {
        DB::beginTransaction();

        try {
            return $read();
        } catch (HttpException|AuthorizationException) {
            throw new UnreadablePage('This employee may not open this.');
        } finally {
            DB::rollBack();
        }
    }
}
