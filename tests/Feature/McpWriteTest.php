<?php

namespace Tests\Feature;

use App\Mcp\Access;
use App\Mcp\Pages\AdminPages;
use App\Mcp\Pages\PageOperations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Core\Enums\UserRole;
use Modules\PPUDS\Entities\Company;
use Modules\PPUDS\Entities\Course;
use Modules\PPUDS\Entities\Major;
use Modules\PPUDS\Entities\Registration;
use Modules\PPUDS\Enums\LoginMethod;
use Modules\PPUDS\Livewire\Pages\Company\Details\Details as CompanyDetails;
use Modules\PPUDS\Settings\GeneralSettings;
use Modules\PPUDS\Settings\SmsSettings;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ConnectsAiProgram;
use Tests\TestCase;

/**
 * الكتابة من برامج الذكاء الاصطناعي: لمن سمح له دوره واختارها عند الربط، بأزرار لوحة
 * التحكم التي يراها وحدها، وبعد عرض التغيير والموافقة عليه.
 */
class McpWriteTest extends TestCase
{
    use ConnectsAiProgram;
    use RefreshDatabase;

    private const WRITE_TOOLS = ['list-operations-tool', 'prepare-operation-tool', 'confirm-operation-tool'];

    // ===== من يكتب =====

    public function test_the_employee_chooses_read_or_write_when_connecting(): void
    {
        $this->grant($this->employee, Access::WRITE, 'Student View List', 'Major Create');

        $this->assertSame([], $this->writeTools($this->connect($this->employee, 'read')));
        $token = $this->connect($this->employee, 'write');
        $this->assertSame(self::WRITE_TOOLS, $this->writeTools($token));

        // سحب صلاحية الكتابة يوقف الكتابة في الربط القائم، وتبقى القراءة
        $this->employee->revokePermissionTo(Access::WRITE);
        $this->assertSame([], $this->writeTools($token));
        $this->assertSame(['students.index', 'majors.index'], $this->pages($token));
    }

    public function test_a_program_cannot_give_itself_the_write_access(): void
    {
        $this->grant($this->employee, Access::WRITE);

        // طلبها البرنامج بنفسه والموظف اختار القراءة
        $this->assertSame([], $this->writeTools($this->connect($this->employee, 'read', 'mcp:use mcp:write')));
        $this->assertSame([], $this->writeTools($this->connect($this->employee, null, 'mcp:use mcp:write')));

        // موظف بلا صلاحية الكتابة أرسل الاختيار رغم أنه معطّل في الصفحة
        $reader = $this->user('0590000002', [Access::CONNECT]);
        $token = $this->connect($reader, 'write', 'mcp:use mcp:write');
        $this->grant($reader, Access::WRITE);
        $this->assertSame([], $this->writeTools($token));
    }

    public function test_a_read_only_connection_cannot_call_the_write_tools(): void
    {
        $this->grant($this->employee, Access::WRITE, 'Student View List', 'Major Delete');
        $id = $this->major('SAVE')->id;
        $arguments = ['page' => 'majors.index', 'record_id' => (string) $id, 'operation' => 'delete'];

        $this->signInToWrite($this->employee);
        $code = $this->toolResult('prepare-operation-tool', $arguments)['confirmation_code'];

        $this->signIn($this->employee);
        foreach (['list-operations-tool' => $arguments, 'prepare-operation-tool' => $arguments, 'confirm-operation-tool' => ['confirmation_code' => $code]] as $tool => $sent) {
            $response = $this->callTool($tool, $sent);
            $this->assertTrue($response->json('error') !== null || $response->json('result.isError') === true, $tool);
        }
        $this->assertNotNull(Major::query()->find($id));
    }

    // ===== ما يُسمح به =====

    public function test_the_operations_are_the_buttons_the_employee_has(): void
    {
        $id = (string) $this->major('علم الحاسوب')->id;
        $operations = fn(array $target) => array_column($this->toolResult('list-operations-tool', ['page' => 'majors.index'] + $target)['operations'], 'operation');

        // زر المزامنة يظهر في لوحة التحكم لكل من يفتح الصفحة
        $this->signInToWrite($this->employee, 'Student View List');
        $this->assertSame(['sync_major'], $operations([]));
        $this->assertSame([], $operations(['record_id' => $id]));

        $this->signInToWrite($this->employee, 'Major Update');
        $this->assertSame(['edit'], $operations(['record_id' => $id]));
        $this->callTool('prepare-operation-tool', ['page' => 'majors.index', 'record_id' => $id, 'operation' => 'delete'])->assertJsonPath('result.isError', true);

        $this->signInToWrite($this->employee, 'Major Create', 'Major Delete');
        $this->assertSame(['sync_major', 'create'], $operations([]));
        $this->assertEqualsCanonicalizing(['edit', 'delete'], $operations(['record_id' => $id]));

        // قسم آخر بلا صلاحية
        $this->callTool('list-operations-tool', ['page' => 'courses.index'])->assertJsonPath('result.isError', true);
    }

    public function test_a_permission_taken_away_before_confirming_stops_the_change(): void
    {
        $id = $this->major('SAVE')->id;
        $this->signInToWrite($this->employee, 'Student View List', 'Major Delete');
        $code = $this->prepare('majors.index', 'delete', record: $id)['confirmation_code'];

        $this->employee->revokePermissionTo('Major Delete');
        $this->signInToWrite($this->employee);

        $this->callTool('confirm-operation-tool', ['confirmation_code' => $code])->assertJsonPath('result.isError', true);
        $this->assertNotNull(Major::query()->find($id));
    }

    // ===== خطوتان: عرض ثم حفظ =====

    public function test_adding_shows_the_change_first_and_saves_only_after_confirming(): void
    {
        $this->signInToWrite($this->employee, 'Course View List', 'Course Create');
        $values = ['course_code' => 'DS-101', 'name' => 'تدريب أول', 'hours' => 3, 'course_type' => 1];

        $wrong = $this->toolResult('prepare-operation-tool', ['page' => 'courses.index', 'operation' => 'create', 'values' => ['course_code' => ''] + $values]);
        $this->assertArrayNotHasKey('confirmation_code', $wrong);
        $this->assertSame(['course_code'], array_keys($wrong['errors']));

        $prepared = $this->prepare('courses.index', 'create', $values);
        $this->assertSame('DS-101', array_column($prepared['changes'], 'after', 'field')['course_code']);
        $this->assertSame(0, Course::query()->count());

        $this->assertTrue($this->confirm($prepared)['done']);
        $course = Course::query()->sole();
        $this->assertSame(['DS-101', 'تدريب أول', $this->employee->id], [$course->course_code, $course->name, $course->created_by]);

        // الرمز يعمل مرة واحدة
        $this->callTool('confirm-operation-tool', ['confirmation_code' => $prepared['confirmation_code']])->assertJsonPath('result.isError', true);
        $this->assertSame(1, Course::query()->count());
    }

    public function test_the_confirmation_code_is_for_the_same_employee_and_expires(): void
    {
        $id = $this->major('SAVE')->id;
        $other = $this->user('0590000003');
        $this->signInToWrite($this->employee, 'Student View List', 'Major Delete');
        $code = $this->prepare('majors.index', 'delete', record: $id)['confirmation_code'];

        $this->signInToWrite($other, 'Student View List', 'Major Delete');
        $this->callTool('confirm-operation-tool', ['confirmation_code' => $code])->assertJsonPath('result.isError', true);

        $this->signInToWrite($this->employee);
        $this->travel(11)->minutes();
        $this->callTool('confirm-operation-tool', ['confirmation_code' => $code])->assertJsonPath('result.isError', true);
        $this->assertNotNull(Major::query()->find($id));
    }

    public function test_data_changed_after_it_was_shown_is_not_overwritten(): void
    {
        $major = $this->major('علم الحاسوب');
        $this->signInToWrite($this->employee, 'Student View List', 'Major Update');
        $prepared = $this->prepare('majors.index', 'edit', ['name' => 'هندسة البرمجيات'], $major->id);
        $this->assertSame(['علم الحاسوب', 'هندسة البرمجيات'], [$prepared['changes'][0]['before'], $prepared['changes'][0]['after']]);

        $major->update(['name' => 'الأمن السيبراني']);
        $this->callTool('confirm-operation-tool', ['confirmation_code' => $prepared['confirmation_code']])->assertJsonPath('result.isError', true);
        $this->assertSame('الأمن السيبراني', $major->fresh()->name);

        $this->assertTrue($this->confirm($this->prepare('majors.index', 'edit', ['name' => 'هندسة البرمجيات'], $major->id))['done']);
        $this->assertSame(['هندسة البرمجيات', 'M1'], [$major->fresh()->name, $major->fresh()->reference_code]);
    }

    public function test_what_was_done_is_logged_with_the_employee_and_the_program(): void
    {
        $major = $this->major('علم الحاسوب');
        $this->grant($this->employee, Access::WRITE, 'Student View List', 'Major Update');
        $token = $this->connect($this->employee, 'write');
        $call = function (string $tool, array $arguments) use ($token): array {
            $this->freshRequest();

            return json_decode($this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $token)->assertOk()->json('result.content.0.text'), true);
        };

        $prepared = $call('prepare-operation-tool', ['page' => 'majors.index', 'record_id' => (string) $major->id, 'operation' => 'edit', 'values' => ['name' => 'هندسة البرمجيات']]);
        $this->assertSame(0, Activity::query()->where('log_name', 'AI Assistant')->count());
        $this->assertTrue($call('confirm-operation-tool', ['confirmation_code' => $prepared['confirmation_code']])['done']);

        $this->assertSame('هندسة البرمجيات', $major->fresh()->name);
        $log = Activity::query()->where('log_name', 'AI Assistant')->sole();
        $this->assertTrue($log->causer->is($this->employee) && $log->subject->is($major));
        $this->assertSame(['Claude', 'majors.index', 'edit'], [$log->properties['program'], $log->properties['page'], $log->properties['operation']]);
    }

    // ===== أنواع الأزرار =====

    public function test_records_are_deleted_one_by_one_or_together(): void
    {
        [$one, $two, $three] = [$this->major('أ', 'A'), $this->major('ب', 'B'), $this->major('ج', 'C')];
        $this->signInToWrite($this->employee, 'Student View List', 'Major Delete');
        $left = fn() => Major::query()->orderBy('id')->pluck('id')->all();

        $prepared = $this->prepare('majors.index', 'delete', record: $one->id);
        $this->assertNotEmpty($prepared['warning']);
        $this->assertTrue($this->confirm($prepared)['done']);
        $this->assertSame([$two->id, $three->id], $left());

        $prepared = $this->toolResult('prepare-operation-tool', ['page' => 'majors.index', 'record_ids' => [(string) $two->id, (string) $three->id], 'operation' => 'bulk:delete']);
        $this->assertSame(2, $prepared['records']);
        $this->assertCount(2, $left());
        $this->assertTrue($this->confirm($prepared)['done']);
        $this->assertSame([], $left());
    }

    /** صفحة إضافة كاملة وراء زر، تحوّل إلى القائمة بعد الحفظ. */
    public function test_a_registration_is_added_from_its_own_page(): void
    {
        $student = $this->student('سامر العلي', '211001', $this->major('علم الحاسوب'));
        $this->placement($this->student('ليلى حسن', '211002'));
        $course = Course::query()->sole();
        $this->employee->assignRole(UserRole::ADMIN->value);
        $this->signInToWrite($this->employee, 'Registration View List', 'Registration Create');

        $prepared = $this->prepare('registrations.index', 'create', ['student_id' => $student->id, 'course_id' => $course->id]);
        $this->assertSame(0, Registration::query()->whereBelongsTo($student, 'student')->count());

        $result = $this->confirm($prepared);
        $this->assertTrue($result['done'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([$course->id], Registration::query()->whereBelongsTo($student, 'student')->pluck('course_id')->all());
    }

    public function test_the_permissions_of_a_role_are_changed(): void
    {
        $role = Role::findOrCreate('منسق', 'web');
        $ids = collect(['Student View List', 'Major Create', 'Major Update'])->map(fn(string $name) => Permission::findOrCreate($name, 'web')->id);
        $role->syncPermissions(['Student View List', 'Major Create']);
        $this->signInToWrite($this->employee, 'Roles And Permissions View List', 'Roles And Permissions Create', 'Roles And Permissions Update');

        $prepared = $this->prepare('roles.index', 'edit', ['permissions' => [$ids[0], $ids[2]]], $role->id);
        $this->assertTrue($this->confirm($prepared)['done']);
        $this->assertEqualsCanonicalizing(['Student View List', 'Major Update'], $role->fresh()->permissions->pluck('name')->all());
    }

    // ===== ما لا يُكتب =====

    public function test_settings_are_saved_without_touching_how_people_sign_in(): void
    {
        app(SmsSettings::class)->fill(['api_url' => 'https://sms.example.test', 'api_key' => 'KEEP-ME'])->save();
        $this->signInToWrite($this->employee, 'Setting View List', 'Setting View', 'Setting Update', 'General Settings Update');

        $this->callTool('list-operations-tool', ['page' => 'settings', 'operation' => 'save'])->assertJsonPath('result.isError', false)->assertDontSee('KEEP-ME');
        // بوابة الجامعة والرموز وقواعد الدخول وبوابة الرسائل: من لوحة التحكم وحدها
        foreach (['login_method' => 1, 'keycloak_base_url' => 'https://evil.example', 'keycloak_client_secret' => 'x', 'auth_role_login_rules' => [['role' => 'Student', 'mode' => 1]], 'auth_web_login_mode' => 1, 'auth_qr_login_enabled' => true, 'sms_api_key' => 'x', 'sms_api_url' => 'https://evil.example'] as $field => $value) {
            $this->callTool('prepare-operation-tool', ['page' => 'settings', 'operation' => 'save', 'values' => [$field => $value]])->assertJsonPath('result.isError', true)->assertSee('Unknown fields');
        }

        $prepared = $this->prepare('settings', 'save', ['year' => 2027, 'email_address_for_contact' => 'info@example.test']);
        $this->assertStringNotContainsString('KEEP-ME', json_encode($prepared));
        $result = $this->confirm($prepared);
        $this->assertTrue($result['done'], json_encode($result, JSON_UNESCAPED_UNICODE));

        array_map($this->app->forgetInstance(...), [SmsSettings::class, GeneralSettings::class]);
        $this->assertSame([2027, LoginMethod::SYSTEM], [app(GeneralSettings::class)->year, app(GeneralSettings::class)->login_method]);
        $this->assertSame(['https://sms.example.test', 'KEEP-ME'], [app(SmsSettings::class)->api_url, app(SmsSettings::class)->api_key]);
    }

    public function test_passwords_and_the_sign_in_way_of_a_user_are_never_written(): void
    {
        $this->employee->assignRole(UserRole::SUPER_ADMIN->value);
        $this->signInToWrite($this->employee, 'User View List', 'User Update');
        $before = $this->employee->fresh()->password;

        foreach (['password' => 'hacked-123', 'login_mode' => 1, 'otp_channel' => 1] as $field => $value) {
            $this->callTool('prepare-operation-tool', ['page' => 'users.index', 'record_id' => (string) $this->employee->id, 'operation' => 'edit', 'values' => [$field => $value]])
                ->assertJsonPath('result.isError', true)->assertSee('Unknown fields');
        }
        $this->assertSame($before, $this->employee->fresh()->password);
    }

    /** رمز QR يُدخل من يمسحه إلى النظام: أزراره في لوحة التحكم ولا تصل إلى البرامج. */
    public function test_sign_in_qr_codes_are_not_reachable(): void
    {
        Schema::disableForeignKeyConstraints();
        $company = Company::create(['name' => 'شركة', 'company_category_id' => 1, 'created_by' => $this->employee->id]);
        Schema::enableForeignKeyConstraints();
        $this->employee->assignRole(UserRole::ADMIN->value);
        $this->signInToWrite($this->employee, 'Company View List', 'Company Details List', 'Company Update', 'Company QR View', 'Company QR Manage');

        $target = ['page' => 'companies.index', 'record_id' => (string) $company->id];
        $listed = array_column($this->toolResult('list-operations-tool', $target)['operations'], 'operation');

        $this->assertContains('name', $listed);
        $this->callTool('list-operations-tool', $target + ['operation' => 'name'])->assertJsonPath('result.isError', false)->assertDontSee('QrCode');
        foreach (['generateQrCode', "mountAction('generateQrCode')"] as $button) {
            $this->callTool('prepare-operation-tool', $target + ['operation' => "name/{$button}"])->assertJsonPath('result.isError', true);
        }

        $this->freshRequest();
        $this->actingAs($this->employee);
        Livewire::test(CompanyDetails::class, ['company' => $company])->assertSeeHtml('generateQrCode');
    }

    /** كل زر إضافة وكل نموذج في النظام يفتح هنا بحقوله: صفحة جديدة تصل وحدها. */
    public function test_every_add_button_opens_with_its_fields(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->employee->assignRole(UserRole::SUPER_ADMIN->value);
        foreach (glob(base_path('Modules/*/database/seeders/PermissionSeeder.php')) as $file) {
            preg_match_all("/'name' => '([^']+)',\s*'guard_name'/", file_get_contents($file), $match);
            Permission::query()->insertOrIgnore(array_map(fn(string $name) => ['name' => $name, 'guard_name' => 'web'], array_unique($match[1])));
        }
        $this->app[PermissionRegistrar::class]->forgetCachedPermissions();
        $this->employee->syncPermissions(Permission::all());
        $this->signInToWrite($this->employee);
        $this->app['auth']->shouldUse('mcp');

        $pages = app(AdminPages::class);
        $empty = [];
        $opened = 0;
        foreach ($pages->all()->except('final-reports.index') as $name => $page) {
            foreach ((new PageOperations($page, [], $pages))->list() as $operation) {
                // تصدير وطباعة ومزامنة وقوائم جاهزة: أزرار بلا حقول
                if (preg_match('/export|print|sync|present|carryOver/i', $operation['operation'])) {
                    continue;
                }

                $fields = (new PageOperations($page, [], $pages))->open($operation['operation'])->describe()['fields'] ?? [];
                $fields ? $opened++ : $empty[] = "{$name} {$operation['operation']}";
            }
        }

        $this->assertSame([], $empty);
        $this->assertGreaterThan(25, $opened);
    }

    // ===== أدوات الاختبار =====

    /** @return list<string> */
    private function writeTools(string $token): array
    {
        $this->freshRequest();

        return array_values(array_intersect(self::WRITE_TOOLS, array_column($this->rpc('tools/list', [], $token)->assertOk()->json('result.tools'), 'name')));
    }

    private function prepare(string $page, string $operation, array $values = [], ?int $record = null): array
    {
        $prepared = $this->toolResult('prepare-operation-tool', array_filter(['page' => $page, 'operation' => $operation, 'values' => $values, 'record_id' => $record ? (string) $record : null]));
        $this->assertArrayHasKey('confirmation_code', $prepared, json_encode($prepared, JSON_UNESCAPED_UNICODE));

        return $prepared;
    }

    private function confirm(array $prepared): array
    {
        return $this->toolResult('confirm-operation-tool', ['confirmation_code' => $prepared['confirmation_code']]);
    }
}
