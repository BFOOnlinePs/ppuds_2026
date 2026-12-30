<?php

namespace Tests\Feature;

use App\Mcp\Pages\AdminPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as KeycloakUser;
use Livewire\Component;
use Modules\Core\Enums\UserRole;
use Modules\PPUDS\Entities\Major;
use Modules\PPUDS\Enums\LoginMethod;
use Modules\PPUDS\Settings\KeycloakSettings;
use Modules\PPUDS\Settings\SmsSettings;
use Tests\Concerns\ConnectsAiProgram;
use Tests\TestCase;

/**
 * ربط برامج الذكاء الاصطناعي بالنظام: الدخول بـ OAuth (ومنه بوابة الجامعة)، ثم صفحات لوحة
 * التحكم التي تفتحها صلاحيات المستخدم وحدها.
 */
class McpServerTest extends TestCase
{
    use ConnectsAiProgram;
    use RefreshDatabase;

    /** صفحات بلا صلاحية على مسارها، فلا تصل إلى البرامج. صفحة جديدة بلا صلاحية تُسقط الاختبار. */
    private const WITHOUT_PERMISSION = ['dashboard', 'module-selector', 'home', 'profile.index', 'chat-messages.index'];

    // ===== الدخول =====

    public function test_a_program_without_a_token_is_told_where_to_sign_in(): void
    {
        $response = $this->rpc('tools/list')->assertUnauthorized();

        $this->assertStringContainsString('/.well-known/oauth-protected-resource/mcp', $response->headers->get('WWW-Authenticate'));
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', url('/mcp'));
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }

    public function test_an_employee_connects_a_program_through_oauth_and_reads_with_their_own_permissions(): void
    {
        $this->grant($this->employee, 'Course View List');
        $token = $this->connect($this->employee);

        $this->assertSame(['get-connected-account-tool', 'list-pages-tool', 'read-page-tool', 'read-record-tool'], array_column($this->rpc('tools/list', [], $token)->assertOk()->json('result.tools'), 'name'));
        $this->assertSame(['courses.index'], $this->pages($token));

        // منح صلاحية أو سحبها يسري على الربط القائم فوراً
        $this->grant($this->employee, 'TrainingPlan View List');
        $this->assertSame(['courses.index', 'training-plans.index'], $this->pages($token));

        $this->employee->revokePermissionTo('TrainingPlan View List');
        $this->assertSame(['courses.index'], $this->pages($token));

        $this->employee->revokePermissionTo('AI Assistant Connect');
        $this->freshRequest();
        $this->rpc('tools/list', [], $token)->assertForbidden();
    }

    /** النظام يرسل الدخول إلى بوابة الجامعة (midad)، وبعدها يعود المستخدم إلى صفحة الموافقة نفسها. */
    public function test_signing_in_through_the_university_portal_returns_to_the_approval_page(): void
    {
        $this->loginMethod(LoginMethod::PPU);
        $this->grant($this->employee, 'Course View List');
        $clientId = $this->registerProgram();
        $verifier = Str::random(64);
        $url = $this->authorizeUrl($clientId, $verifier);

        $part = fn(array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $jwt = $part(['alg' => 'none']) . '.' . $part(['preferred_username' => 'employee', 'email' => $this->employee->email, 'exp' => now()->addHour()->timestamp]) . '.x';
        $portal = \Mockery::mock();
        $portal->shouldReceive('redirect')->andReturn(redirect('https://midad.example.test/auth'));
        $portal->shouldReceive('user')->andReturn((new KeycloakUser)->map(['nickname' => 'employee', 'email' => $this->employee->email, 'name' => 'موظف'])->setToken($jwt)->setRefreshToken($jwt));
        Socialite::shouldReceive('driver')->with('keycloak')->andReturn($portal);

        $this->get($url)->assertRedirect(route('keycloak.redirect'));
        $this->get(route('keycloak.redirect'))->assertRedirect('https://midad.example.test/auth');
        $back = $this->get(route('keycloak.callback', ['code' => 'abc', 'state' => 'xyz']))->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/oauth/authorize?', $back);
        $this->assertAuthenticatedAs($this->employee, 'web');

        $page = $this->get($back)->assertOk()->assertSee('Claude')->assertSee(__('Approve connection'));
        $this->assertSame(['courses.index'], $this->pages($this->approve($page, $clientId, $verifier)));
    }

    public function test_a_user_without_the_connect_permission_cannot_approve_or_use_a_connection(): void
    {
        $customer = $this->user('0590000002', ['Course View List']);

        $this->actingAs($customer)->get($this->authorizeUrl($this->registerProgram(), Str::random(64)))
            ->assertOk()
            ->assertSee(__('Your account does not have permission to connect AI programs. Ask the administrator for it.'))
            ->assertDontSee(__('Approve connection'));

        $this->signIn($customer);
        $this->rpc('tools/list')->assertForbidden();
    }

    public function test_only_known_programs_can_register(): void
    {
        foreach (['https://evil.example/callback', 'https://claude.ai.evil.example/callback'] as $uri) {
            $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$uri]])->assertStatus(400);
        }

        foreach ([self::CALLBACK, 'https://chatgpt.com/connector/oauth/abc', 'http://127.0.0.1:33418/', 'http://localhost:3118/callback', 'cursor://anysphere.cursor-mcp/oauth/callback'] as $uri) {
            $this->postJson('/oauth/register', ['client_name' => 'AI', 'redirect_uris' => [$uri]])->assertCreated();
        }
    }

    public function test_an_app_token_does_not_open_the_server(): void
    {
        $token = $this->employee->createToken('app')->plainTextToken;

        $this->rpc('tools/list', [], $token)->assertUnauthorized();
    }

    // ===== الصلاحيات والبيانات =====

    /** كل صفحة في النظام: لا تظهر ولا تُقرأ إلا بصلاحية مسارها، وتُقرأ بها. */
    public function test_every_page_opens_with_the_permission_of_its_route_and_only_with_it(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $pages = collect(app('router')->getRoutes()->getRoutesByName())
            ->filter(fn(Route $route) => in_array('GET', $route->methods()) && $route->parameterNames() === []
                && str_starts_with((string) $route->getAction('controller'), 'Modules\\') && is_subclass_of(Str::before($route->getAction('controller'), '@'), Component::class))
            ->map(fn(Route $route) => Str::after(collect($route->gatherMiddleware())->first(fn($middleware) => str_starts_with($middleware, 'can:'), ''), 'can:'))
            // الإضافة عملية في صفحة جدولها، ومحادثات المساعد الداخلي ليست بيانات، والتسليم النهائي مغلق في الإعدادات
            ->reject(fn(string $permission, string $page) => str_ends_with($permission, ' Create') || in_array($page, ['ai-assistant.index', 'final-reports.index'], true));

        $this->assertEqualsCanonicalizing(self::WITHOUT_PERMISSION, $pages->filter(fn(string $permission) => $permission === '')->keys()->all());
        $groups = $pages->filter()->groupBy(fn(string $permission) => $permission, true);
        $this->assertGreaterThan(40, $pages->filter()->count());

        $this->signIn($this->employee);
        $this->assertSame([], $this->pages());

        foreach ($groups as $permission => $group) {
            $names = $group->keys()->all();
            foreach ($names as $page) {
                $this->callTool('read-page-tool', ['page' => $page])->assertJsonPath('result.isError', true);
            }

            $this->grant($this->employee, $permission);
            $this->signIn($this->employee);
            $list = $this->toolResult('list-pages-tool');
            $this->assertEqualsCanonicalizing($names, array_column($list, 'page'));

            foreach ($list as $page) {
                $this->assertNotSame($page['page'], $page['title']);
                $this->assertSame($page['title'], $this->toolResult('read-page-tool', ['page' => $page['page']])['title']);
            }

            $this->employee->revokePermissionTo($permission);
            $this->signIn($this->employee);
        }
    }

    public function test_a_page_is_searched_filtered_and_sorted_like_the_screen(): void
    {
        $this->grant($this->employee, 'Student View List');
        $this->employee->assignRole(UserRole::ADMIN->value);
        $this->student('سامر العلي', '211001', $this->major('علم الحاسوب', 'CS'));
        $this->student('ليلى حسن', '211002', $this->major('التمريض', 'NUR'));
        $this->signIn($this->employee);

        $students = fn(array $arguments) => $this->toolResult('read-page-tool', ['page' => 'students.index'] + $arguments);
        $page = $students(['limit' => 1]);
        $this->assertSame([2, 1, 2, 1], [$page['total'], $page['page'], $page['last_page'], count($page['rows'])]);
        $this->assertSame(['قائمة الطلاب', 'إدارة التدريب العملي'], [$page['title'], $page['section']]);

        $found = $students(['search' => 'سامر']);
        $this->assertSame(1, $found['total']);
        $this->assertStringContainsString('سامر العلي', $found['rows'][0]['user.name']);
        $this->assertSame(1, $students(['filters' => ['user_name.name' => 'ليلى']])['total']);

        $majors = fn(string $direction) => array_column($this->toolResult('read-page-tool', ['page' => 'majors.index', 'sort' => 'reference_code', 'direction' => $direction])['rows'], 'reference_code');
        $this->assertSame([['CS', 'NUR'], ['NUR', 'CS']], [$majors('asc'), $majors('desc')]);

        foreach ([['filters' => ['nonsense' => 1]], ['sort' => 'nonsense']] as $wrong) {
            $this->callTool('read-page-tool', ['page' => 'majors.index'] + $wrong)->assertJsonPath('result.isError', true);
        }
    }

    public function test_the_file_of_a_student_opens_only_with_its_permission(): void
    {
        $this->grant($this->employee, 'Student View List');
        $this->employee->assignRole(UserRole::ADMIN->value);
        $student = $this->student('سامر العلي', '211001', $this->major('علم الحاسوب'));
        $this->placement($student);
        $read = fn(array $arguments = []) => $this->toolResult('read-record-tool', ['page' => 'students.index', 'record_id' => (string) $student->studentProfile->id] + $arguments);

        $this->signIn($this->employee);
        $this->assertNotContains('details', [$read()['view'], ...$read()['other_views']]);
        $this->callTool('read-record-tool', ['page' => 'students.index', 'record_id' => (string) $student->studentProfile->id, 'view' => 'details'])->assertJsonPath('result.isError', true);

        $this->grant($this->employee, 'Student Details List', 'Student Delete');
        $this->signIn($this->employee);
        $file = $read(['view' => 'details']);
        $this->assertContains('سامر العلي', array_column($file['fields'], 'value'));
        $this->assertNotEmpty($file['content']);

        // زر الحذف ليس للعرض
        $this->callTool('read-record-tool', ['page' => 'students.index', 'record_id' => (string) $student->studentProfile->id, 'view' => 'delete'])->assertJsonPath('result.isError', true);
        $this->assertNotSoftDeleted($student->studentProfile);
        $this->callTool('read-record-tool', ['page' => 'students.index', 'record_id' => '999999'])->assertJsonPath('result.isError', true);
    }

    /** الصلاحية نفسها، لكن كل مستخدم يرى ما يخصه كما في لوحة التحكم. */
    public function test_supervisors_and_students_see_only_their_own_students(): void
    {
        [$mine, $other] = [$this->student('سامر العلي', '211001'), $this->student('ليلى حسن', '211002')];
        $supervisor = $this->user('0590000004', ['AI Assistant Connect', 'Student View List', 'StudentCompany View List'], 'مشرف');
        $supervisor->assignRole(UserRole::PRACTICAL_TRAINING_SUPERVISOR->value);
        $this->placement($mine)->registration->update(['supervisor_id' => $supervisor->id]);
        $hidden = $this->placement($other);
        $this->grant($mine, 'AI Assistant Connect', 'StudentCompany View List');

        $this->signIn($supervisor);
        $this->assertSame(1, $this->toolResult('read-page-tool', ['page' => 'students.index'])['total']);
        $placements = $this->toolResult('read-page-tool', ['page' => 'student-companies.index']);
        $this->assertSame([1, 0], [substr_count(json_encode($placements, JSON_UNESCAPED_UNICODE), '211001') > 0 ? 1 : 0, substr_count(json_encode($placements, JSON_UNESCAPED_UNICODE), '211002')]);
        $this->callTool('read-record-tool', ['page' => 'student-companies.index', 'record_id' => (string) $hidden->id])->assertJsonPath('result.isError', true);
        $this->callTool('read-record-tool', ['page' => 'students.index', 'record_id' => (string) $other->studentProfile->id])->assertJsonPath('result.isError', true);

        $this->signIn($mine);
        $this->assertSame(1, $this->toolResult('read-page-tool', ['page' => 'student-companies.index'])['total']);
        $this->callTool('read-record-tool', ['page' => 'student-companies.index', 'record_id' => (string) $hidden->id])->assertJsonPath('result.isError', true);
    }

    /** الصفحة نفسها تمنع حساب الشركة عند فتحها رغم صلاحيته، فلا تظهر له هنا أيضاً. */
    public function test_a_page_that_refuses_a_role_refuses_it_here(): void
    {
        $supervisor = $this->user('0590000004', ['AI Assistant Connect', 'AI Assistant Write', 'Company View List', 'Company Category View List', 'Company Create'], 'مشرف شركة');
        $supervisor->assignRole(UserRole::COMPANY_SUPERVISOR->value);

        $this->signInToWrite($supervisor);
        $this->assertNotContains('companies.index', $this->pages());
        $this->assertContains('company-category.index', $this->pages());
        foreach ([['read-page-tool', []], ['list-operations-tool', []], ['prepare-operation-tool', ['operation' => 'create']], ['read-record-tool', ['record_id' => '1']]] as [$tool, $arguments]) {
            $this->callTool($tool, ['page' => 'companies.index'] + $arguments)->assertJsonPath('result.isError', true)->assertSee('may not open');
        }
    }

    public function test_sign_in_settings_and_keys_never_leave_the_system(): void
    {
        $this->grant($this->employee, 'Setting View List', 'Setting Update');
        app(KeycloakSettings::class)->fill(['client_secret' => 'LEAK-1'])->save();
        app(SmsSettings::class)->fill(['api_key' => 'LEAK-2'])->save();

        $this->signIn($this->employee);
        $settings = $this->callTool('read-page-tool', ['page' => 'settings'])->assertJsonPath('result.isError', false)->assertDontSee('LEAK-1')->assertDontSee('LEAK-2');
        $fields = array_column(json_decode($settings->json('result.content.0.text'), true)['fields'], 'name');

        $this->assertContains('site_name', $fields);
        $this->assertSame([], preg_grep('/keycloak|auth|sms|login|otp|qr/i', $fields));
    }

    /** تقرير بلا جدول: حقول التصفية فيه تُعبَّأ كأنها فلاتر. */
    public function test_a_report_page_takes_its_own_fields_as_filters(): void
    {
        $this->grant($this->employee, 'Report View List');
        $this->employee->assignRole(UserRole::ADMIN->value);
        $this->signIn($this->employee);
        $read = fn(array $filters) => array_column($this->toolResult('read-page-tool', ['page' => 'non-compliance-reports.index', 'filters' => $filters])['fields'], 'value', 'name');

        $this->assertEquals(2025, $read(['year' => 2025])['year']);
        $this->callTool('read-page-tool', ['page' => 'non-compliance-reports.index', 'filters' => ['nonsense' => 1]])->assertJsonPath('result.isError', true);
    }

    /** ما قد تكتبه صفحة أثناء عرضها لا يبقى. */
    public function test_reading_leaves_nothing_in_the_database(): void
    {
        try {
            app(AdminPages::class)->readOnly(function () {
                $this->major('مؤقت');
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException) {
        }
        app(AdminPages::class)->readOnly(fn() => $this->major('مؤقت'));

        $this->assertSame(0, Major::query()->count());
    }

    public function test_the_connection_tells_which_account_and_roles_it_uses(): void
    {
        $this->employee->assignRole(UserRole::SUPER_ADMIN->value);
        $this->grant($this->employee, 'AI Assistant Write');
        $this->signIn($this->employee);

        $this->assertSame(
            ['name' => 'موظف', 'email' => '0590000001@example.test', 'roles' => ['Super Admin'], 'access' => 'read only', 'write_permission' => true],
            $this->toolResult('get-connected-account-tool'),
        );
    }
}
