<?php

namespace Tests\Concerns;

use App\Mcp\Access;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Modules\Core\Entities\User;
use Modules\Core\Enums\UserRole;
use Modules\PPUDS\Entities\Course;
use Modules\PPUDS\Entities\Major;
use Modules\PPUDS\Entities\Registration;
use Modules\PPUDS\Entities\StudentCompany;
use Modules\PPUDS\Entities\StudentProfile;
use Modules\PPUDS\Enums\LoginMethod;
use Modules\PPUDS\Settings\GeneralSettings;
use phpseclib3\Crypt\RSA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * موظف وبرنامج ذكاء اصطناعي مربوط بحسابه، وبيانات تجربة.
 * migrations المشروع لا تعمل على SQLite، فلها قاعدة MySQL مخصصة كما في TrainingPlanTest:
 * DB_CONNECTION=mysql DB_DATABASE=ppuds_2026_test vendor/bin/phpunit --filter Mcp
 */
trait ConnectsAiProgram
{
    protected const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    protected static ?array $keys = null;

    protected User $employee;

    protected function setUp(): void
    {
        if (! str_ends_with((string) getenv('DB_DATABASE'), '_test')) {
            $this->markTestSkipped('Requires a dedicated MySQL test database.');
        }

        parent::setUp();

        app()->setLocale('ar');
        $this->loginMethod(LoginMethod::SYSTEM);

        if (! self::$keys) {
            $key = RSA::createKey(2048);
            self::$keys = ['passport.private_key' => (string) $key, 'passport.public_key' => (string) $key->getPublicKey()];
        }
        config(self::$keys);

        // أدوار النظام التي تبني الصفحات فلاترها منها
        array_map(fn(UserRole $role) => Role::findOrCreate($role->value, 'web'), UserRole::cases());
        $this->employee = $this->user('0590000001', ['AI Assistant Connect']);
    }

    protected function user(string $phone, array $permissions = [], string $name = 'موظف'): User
    {
        $user = User::forceCreate([
            'name' => $name,
            'email' => "{$phone}@example.test",
            'phone' => $phone,
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
        ]);
        $this->grant($user, ...$permissions);

        return $user;
    }

    protected function grant(User $user, string ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    protected function signIn(User $user, string ...$scopes): void
    {
        $this->freshRequest();
        Passport::actingAs($user->fresh(), ['mcp:use', ...$scopes], 'mcp');
    }

    /** ربط «قراءة وكتابة» لموظف دوره يسمح بها. */
    protected function signInToWrite(User $user, string ...$permissions): void
    {
        $this->grant($user, Access::CONNECT, Access::WRITE, ...$permissions);
        $this->signIn($user, Access::WRITE_SCOPE);
    }

    /** في الواقع كل طلب مستقل؛ وفي الاختبار يبقى المستخدم محفوظاً في الحارس من طلب لآخر. */
    protected function freshRequest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        collect($this->app['router']->getRoutes()->getRoutes())->each->flushController();
    }

    protected function registerProgram(): string
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::CALLBACK]])->assertCreated()->json('client_id');
    }

    protected function authorizeUrl(string $clientId, string $verifier, string $scope = 'mcp:use'): string
    {
        return url('/oauth/authorize') . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'scope' => $scope,
            'state' => 'xyz',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => url('/mcp'),
        ]);
    }

    /** رحلة الربط كاملة كما يقوم بها برنامج مثل Claude، وترجع رمز الدخول. */
    protected function connect(User $user, ?string $access = null, string $scope = 'mcp:use'): string
    {
        $this->freshRequest();
        $clientId = $this->registerProgram();
        $verifier = Str::random(64);
        $url = $this->authorizeUrl($clientId, $verifier, $scope);

        $this->get($url)->assertRedirect(route('login'));
        $login = $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();
        $this->assertStringContainsString('/oauth/authorize?', $login->headers->get('Location'));

        $page = $this->get($url)->assertOk()->assertSee('Claude')->assertSee('claude.ai')->assertSee(__('Approve connection'));
        $token = $this->approve($page, $clientId, $verifier, $access);

        $this->post('/logout');

        return $token;
    }

    /** الموافقة في صفحتها ثم استلام البرنامج لرمز الدخول. */
    protected function approve(TestResponse $page, string $clientId, string $verifier, ?string $access = null): string
    {
        preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $match);

        $callback = $this->post('/oauth/authorize', ['auth_token' => $match[1]] + array_filter(['access' => $access]))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::CALLBACK, $callback);
        parse_str(parse_url($callback, PHP_URL_QUERY), $query);
        $this->assertSame('xyz', $query['state']);

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token'])->json('access_token');
    }

    protected function rpc(string $method, array $params = [], ?string $token = null): TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], $token ? ['Authorization' => "Bearer $token"] : []);
    }

    protected function callTool(string $tool, array $arguments = []): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);
    }

    protected function toolResult(string $tool, array $arguments = []): array
    {
        $response = $this->callTool($tool, $arguments)->assertOk();
        $this->assertNotTrue($response->json('result.isError'), $response->getContent());

        return json_decode($response->json('result.content.0.text'), true);
    }

    /** @return list<string> */
    protected function pages(?string $token = null): array
    {
        if ($token) {
            $this->freshRequest();
        }

        $response = $this->rpc('tools/call', ['name' => 'list-pages-tool', 'arguments' => (object) []], $token)->assertOk();

        return array_column(json_decode($response->json('result.content.0.text'), true), 'page');
    }

    protected function loginMethod(LoginMethod $method): void
    {
        $settings = app(GeneralSettings::class);
        $settings->login_method = $method;
        $settings->save();
    }

    protected function major(string $name, string $code = 'M1'): Major
    {
        return Major::create(['name' => $name, 'reference_code' => $code, 'created_by' => $this->employee->id]);
    }

    protected function student(string $name, string $number, ?Major $major = null): User
    {
        $student = $this->user("05{$number}", [], $name);
        $student->assignRole(UserRole::STUDENT->value);
        StudentProfile::query()->forceCreate(['user_id' => $student->id, 'major_id' => $major?->id, 'student_number' => $number]);

        return $student;
    }

    protected function placement(User $student, array $attributes = []): StudentCompany
    {
        $course = Course::query()->first() ?? Course::create(['course_code' => 'STAGE-1', 'hours' => 3, 'name' => 'تدريب', 'created_by' => $this->employee->id]);
        $registration = Registration::create(['student_id' => $student->id, 'course_id' => $course->id, 'semester' => 1, 'year' => 2026, 'created_by' => $this->employee->id]);

        return StudentCompany::create($attributes + ['registration_id' => $registration->id, 'student_id' => $student->id, 'created_by' => $this->employee->id]);
    }
}
